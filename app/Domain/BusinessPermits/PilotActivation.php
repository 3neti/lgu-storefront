<?php

namespace App\Domain\BusinessPermits;

use DateTimeInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class PilotActivation
{
    public function current(): ?object
    {
        $latest = DB::table('permit_pilot_activations')->latest('id')->first();

        if (! $latest || $latest->deactivated_at || ($latest->expires_at && now()->gte($latest->expires_at))) {
            return null;
        }

        return $latest;
    }

    public function forCustomer(int $customerId): ?object
    {
        $activation = $this->current();
        if ($activation?->rehearsal_customer_id
            && (! LocalPermitSimulation::enabledForLocalStorefront() || (int) $activation->rehearsal_customer_id !== $customerId)) {
            return null;
        }

        return $activation;
    }

    public function policy(int $activationId, string $sku): array
    {
        $activation = DB::table('permit_pilot_activations')->find($activationId);
        abort_unless($activation && hash_equals($activation->policy_hash, hash('sha256', $activation->instant_policies)), 409);

        $policy = json_decode($activation->instant_policies, true, flags: JSON_THROW_ON_ERROR)[$sku] ?? null;
        abort_unless($policy, 409);

        return $policy;
    }

    public function review(int $revisionId, ?int $definitionId): array
    {
        $revision = DB::table('permit_rule_revisions')->find($revisionId);
        if (! $revision || ! hash_equals($revision->fingerprint, hash('sha256', $revision->rules))) {
            throw ValidationException::withMessages(['pilot' => 'Select an intact published rule revision.']);
        }

        if (data_get(json_decode($revision->rules, true, flags: JSON_THROW_ON_ERROR), 'kind') === 'renewal_development') {
            throw ValidationException::withMessages(['pilot' => 'A development renewal revision cannot activate checkout.']);
        }

        $results = app(CommissioningRulePublication::class)->review($revision->municipality_key, $revision->rules);
        $commissioning = app(PermitCommissioning::class);
        $policies = [];
        $errors = [];
        $needsOffice = false;

        foreach ($results as $sku => $answers) {
            foreach ($answers as $answer => $result) {
                if (! $result['tasks']) {
                    $policy = LocalPermitSimulation::checkoutPolicy($revisionId, $sku)
                        ?? config('permit-workflow.instant', [])[$sku] ?? [];
                    if (empty($policy['definition_id'])) {
                        $errors[] = "{$sku}: Configure a fixed-fee checkout policy with a published instant workflow.";

                        continue;
                    }
                    $error = $commissioning->instantReadiness($policy);
                    if ($error) {
                        $errors[] = "{$sku} ({$answer}): {$error}";

                        continue;
                    }

                    $instant = $this->definition((int) $policy['definition_id'], $revision->municipality_key, 'instant_permit');
                    [$whole, $cents] = explode('.', $policy['amount']);
                    if (! $instant || isset($policy['system_actor']) !== ((int) $instant->version >= 2)
                        || $result['total_minor'] !== (int) $whole * 100 + (int) $cents || $result['authority'] !== $policy['authority']) {
                        $errors[] = "{$sku} ({$answer}): Match the published instant definition, actor, fee and authority to this revision.";

                        continue;
                    }
                    $policies[$sku] = InstantCheckout::validatePolicy($policy);

                    continue;
                }

                $needsOffice = true;
                $task = $result['tasks'][0];
                if (count($result['tasks']) !== 1 || $task['office'] !== 'engineering' || $task['action'] !== 'Site visit'
                    || in_array('manual', array_column($result['fees'], 'outcome'), true)
                    || ! in_array('fixed', array_column($result['fees'], 'outcome'), true)) {
                    $errors[] = "{$sku} ({$answer}): The pilot supports fixed-fee rules and one Engineering site visit.";
                }
            }
        }

        if ($needsOffice) {
            if (! $this->definition($definitionId, $revision->municipality_key, 'office_permit')) {
                $errors[] = 'Select a published office workflow for this municipality.';
            }
            $office = DB::table('permit_offices')->where('municipality_key', $revision->municipality_key)
                ->where('code', 'engineering')->where('active', true)->first();
            if (! $office || app(OfficeTaskAssignments::class)->resolve($office->id)['kind'] === 'hold') {
                $errors[] = 'Engineering needs an eligible officer or authorized delegate.';
            }
            if (! $commissioning->hasIndependentAssessmentActors()) {
                $errors[] = 'Assessment requires three distinct active staff accounts with the appropriate permissions.';
            }
        }

        if (! app(XChangePartnerClient::class)->enabled()) {
            $errors[] = 'Configure QR Ph for this deployment.';
        }

        return compact('revision', 'results', 'policies', 'needsOffice') + ['errors' => array_values(array_unique($errors))];
    }

    public function activate(int $revisionId, ?int $definitionId, string $authority, int $actor, ?DateTimeInterface $expires = null, ?int $rehearsalCustomer = null): int
    {
        return DB::transaction(function () use ($revisionId, $definitionId, $authority, $actor, $expires, $rehearsalCustomer) {
            $review = $this->review($revisionId, $definitionId);
            if ($review['errors']) {
                throw ValidationException::withMessages(['pilot' => $review['errors']]);
            }

            $policies = json_encode($review['policies'], JSON_THROW_ON_ERROR);

            return DB::table('permit_pilot_activations')->insertGetId([
                'revision_id' => $revisionId, 'office_definition_id' => $review['needsOffice'] ? $definitionId : null,
                'instant_policies' => $policies, 'policy_hash' => hash('sha256', $policies),
                'authority_reference' => $authority, 'activated_by' => $actor, 'activated_at' => now(), 'expires_at' => $expires, 'rehearsal_customer_id' => $rehearsalCustomer,
            ]);
        });
    }

    public function deactivate(int $activationId, int $actor): void
    {
        DB::table('permit_pilot_activations')->where('id', $activationId)->whereNull('deactivated_at')
            ->update(['deactivated_at' => now(), 'deactivated_by' => $actor]);
    }

    private function definition(?int $id, string $municipality, string $workflow): ?object
    {
        $record = DB::table('permit_workflow_definitions')->where('id', $id)->where('municipality_key', $municipality)
            ->where('workflow', $workflow)->whereNotNull('published_at')->first();
        if (! $record) {
            return null;
        }

        try {
            app(ConfigurableWorkflowDefinition::class)->validatePinned($record->definition, $record->definition_hash);
            app(StaffWorkflowEvidenceValidator::class)->validate($record->definition);
        } catch (RuntimeException) {
            return null;
        }

        return $record;
    }
}
