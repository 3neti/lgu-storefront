<?php

namespace App\Domain\BusinessPermits;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PermitRulePin
{
    public function asksAboutAlterations(string $sku): bool
    {
        $id = config('permit-workflow.rule_revision_id');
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

        $id = config('permit-workflow.rule_revision_id');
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
            $definition = DB::table('permit_workflow_definitions')->find(config('permit-workflow.rule_office_definition_id'));
            $this->require($definition && $definition->published_at && $definition->workflow === 'office_permit'
                && $definition->municipality_key === $revision->municipality_key, 'Configure a published office workflow for this municipality.');
            foreach ($effective['tasks'] as $task) {
                $this->require($task['office'] === 'engineering' && $task['action'] === 'Site visit', 'This pilot supports an Engineering site visit only.');
            }
        }
        if (! $effective['tasks']) {
            $this->require(InstantCheckout::policy($application->fee_sku) !== null, 'Configure instant checkout for this commissioned SKU.');
        }
        $snapshot = json_encode($effective, JSON_THROW_ON_ERROR);
        DB::table('permit_application_rule_pins')->insert([
            'application_id' => $application->id, 'revision_id' => $revision->id, 'definition_id' => $definition?->id,
            'fingerprint' => $revision->fingerprint, 'premises_altered' => $altered, 'effective_rules' => $snapshot,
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

        return json_decode($pin->effective_rules, true, flags: JSON_THROW_ON_ERROR) + [
            'revision_id' => $pin->revision_id, 'definition_id' => $pin->definition_id,
        ];
    }

    private function require(bool $valid, string $message): void
    {
        if (! $valid) {
            throw ValidationException::withMessages(['premises_altered' => $message]);
        }
    }
}
