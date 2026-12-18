<?php

namespace App\Domain\BusinessPermits;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PermitRulePin
{
    public function asksAboutAlterations(string $sku, ?int $customerId = null): bool
    {
        $activation = $customerId ? app(PilotActivation::class)->forCustomer($customerId) : null;
        $id = $activation->revision_id ?? config('permit-workflow.rule_revision_id');
        $revision = $id ? DB::table('permit_rule_revisions')->find($id) : null;
        $rules = $revision ? json_decode($revision->rules, true, flags: JSON_THROW_ON_ERROR) : [];
        if (! isset($rules['skus'][$sku])) {
            return false;
        }

        return app(CommissioningRulePreview::class)->resolve($rules, $sku, null)['question_required'];
    }

    public function pin(BusinessPermitApplication $application, ?bool $altered): ?array
    {
        $existing = $this->find($application->id);
        if ($existing || $application->status !== ApplicationStatus::Draft) {
            return $existing;
        }

        $activation = app(PilotActivation::class)->forCustomer((int) $application->customer_id);
        $id = $activation->revision_id ?? config('permit-workflow.rule_revision_id');
        if (! $id) {
            return null;
        }
        $revision = DB::table('permit_rule_revisions')->find($id);
        $this->require($revision && hash_equals($revision->fingerprint, hash('sha256', $revision->rules)), 'The configured rule revision is unavailable or has changed.');
        $rules = json_decode($revision->rules, true, flags: JSON_THROW_ON_ERROR);
        if (! isset($rules['skus'][$application->fee_sku])) {
            return null;
        }
        $effective = app(CommissioningRulePreview::class)->resolve($rules, $application->fee_sku, $altered);
        $this->require($effective['errors'] === [], implode(' ', $effective['errors']));
        $this->require(! in_array('manual', array_column($effective['fees'], 'outcome'), true), 'Manual fee determination is unavailable for this pilot.');
        $definition = null;
        if ($effective['tasks']) {
            $this->require(count($effective['tasks']) === 1, 'The pilot supports one Engineering exception per application.');
            $definition = DB::table('permit_workflow_definitions')->find($activation ? $activation->office_definition_id : config('permit-workflow.rule_office_definition_id'));
            $this->require($definition && $definition->published_at && $definition->workflow === 'office_permit'
                && $definition->municipality_key === $revision->municipality_key, 'Configure a published office workflow for this municipality.');
            foreach ($effective['tasks'] as $task) {
                $this->require($task['office'] === 'engineering' && $task['action'] === 'Site visit', 'This pilot supports an Engineering site visit only.');
            }
        }
        if (! $effective['tasks']) {
            $this->require(! $activation || isset(config('permit-workflow.instant', [])[$application->fee_sku])
                || LocalPermitSimulation::checkoutPolicy((int) $revision->id, $application->fee_sku) !== null, 'Online checkout for this classification is paused.');
            $this->require(InstantCheckout::policy($application->fee_sku, $activation?->id) !== null, 'Configure instant checkout for this commissioned SKU.');
        }
        $snapshot = json_encode($effective, JSON_THROW_ON_ERROR);
        DB::table('permit_application_rule_pins')->insert([
            'application_id' => $application->id, 'revision_id' => $revision->id, 'definition_id' => $definition?->id,
            'pilot_activation_id' => $activation?->id, 'fingerprint' => $revision->fingerprint, 'premises_altered' => $altered, 'effective_rules' => $snapshot,
            'effective_hash' => hash('sha256', $snapshot), 'created_at' => now(),
        ]);

        return $this->find($application->id);
    }

    public function find(int $applicationId): ?array
    {
        $pin = DB::table('permit_application_rule_pins')->where('application_id', $applicationId)->first();
        if (! $pin) {
            return null;
        }
        $revision = DB::table('permit_rule_revisions')->find($pin->revision_id);
        $this->require($revision && hash_equals($pin->fingerprint, hash('sha256', $revision->rules))
            && hash_equals($pin->effective_hash, hash('sha256', $pin->effective_rules)), 'The pinned commissioning evidence changed.');

        $original = json_decode($pin->effective_rules, true, flags: JSON_THROW_ON_ERROR);
        $correction = DB::table('permit_classification_corrections')->where('application_id', $applicationId)->latest('id')->first();
        $effective = $original;
        if ($correction) {
            $this->require((int) $correction->revision_id === (int) $pin->revision_id
                && hash_equals($correction->effective_hash, hash('sha256', $correction->effective_rules)), 'The classification correction evidence changed.');
            $effective = json_decode($correction->effective_rules, true, flags: JSON_THROW_ON_ERROR);
            $this->require($effective['sku'] === $correction->corrected_sku && $effective['classification_name'] === $correction->corrected_name, 'The classification correction evidence is inconsistent.');
        }

        return $effective + [
            'revision_id' => $pin->revision_id, 'definition_id' => $pin->definition_id, 'pilot_activation_id' => $pin->pilot_activation_id,
            'declared_sku' => $original['sku'], 'premises_altered' => $pin->premises_altered,
            'correction' => $correction,
        ];
    }

    public function correctionOptions(int $applicationId): array
    {
        $pin = $this->find($applicationId);
        if (! $pin || ! $pin['tasks'] || isset($pin['building'])) {
            return [];
        }
        $revision = DB::table('permit_rule_revisions')->find($pin['revision_id']);
        $rules = json_decode($revision->rules, true, flags: JSON_THROW_ON_ERROR);
        $choices = [];
        foreach ($rules['skus'] as $sku => $selection) {
            if ($sku === $pin['sku'] || $selection['category'] !== $pin['category']) {
                continue;
            }
            $result = app(CommissioningRulePreview::class)->resolve($rules, $sku, $pin['premises_altered'] === null ? null : (bool) $pin['premises_altered']);
            if ($result['errors'] || in_array('manual', array_column($result['fees'], 'outcome'), true)
                || $result['authority'] !== $pin['authority'] || ! array_filter($result['fees'], fn ($fee) => $fee['outcome'] === 'fixed')) {
                continue;
            }
            foreach ($result['tasks'] as $task) {
                if ($task['office'] !== 'engineering' || $task['action'] !== 'Site visit') {
                    continue 2;
                }
            }
            $name = DB::table('product_flat')->where('sku', $sku)->where('status', 1)->where('visible_individually', 1)
                ->orderBy('id')->value('name');
            if ($name) {
                $choices[$sku] = $result + ['classification_name' => $name];
            }
        }

        return $choices;
    }

    private function require(bool $valid, string $message): void
    {
        if (! $valid) {
            throw ValidationException::withMessages(['premises_altered' => $message]);
        }
    }
}
