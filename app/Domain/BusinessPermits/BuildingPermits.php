<?php

namespace App\Domain\BusinessPermits;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Webkul\Product\Models\Product;

final class BuildingPermits
{
    public const SKU = 'SERVICE-BUILDING-PERMIT';

    public const DOCUMENTS = ['site_plan' => 'Site plan', 'proof_of_site_authority' => 'Proof of authority to build on the site'];

    public const ENGINEERING_INSTRUCTIONS = 'Review the submitted site plan and proof of authority, then record the Engineering outcome.';

    public function developmentEnabled(): bool
    {
        return app()->environment('local', 'testing') && ! app(PilotActivation::class)->current();
    }

    public function selected(): ?object
    {
        if (! $this->developmentEnabled() || ! Schema::hasColumn('permit_commissioning_settings', 'building_revision_id')) {
            return null;
        }

        $id = DB::table('permit_commissioning_settings')->where('id', 1)->value('building_revision_id');

        return $id ? DB::table('permit_rule_revisions')->whereNotNull('published_at')->find($id) : null;
    }

    public function workflows()
    {
        return DB::table('permit_workflow_definitions')->where('workflow', 'office_permit')->whereNotNull('published_at');
    }

    public function commission(int $definitionId, int $feeMinor, int $actor): int
    {
        abort_unless($this->developmentEnabled(), 404);
        $definition = $this->readyDefinition($definitionId);
        $this->require($feeMinor > 0 && $feeMinor <= 99999999999, 'Enter a positive development fee.');
        $rules = json_encode(['kind' => 'building_development', 'definition_id' => $definitionId, 'fee_minor' => $feeMinor], JSON_THROW_ON_ERROR);
        $key = ['municipality_key' => $definition->municipality_key, 'fingerprint' => hash('sha256', $rules)];

        return DB::transaction(function () use ($key, $rules, $actor) {
            DB::table('permit_rule_revisions')->insertOrIgnore($key + ['rules' => $rules, 'published_by' => $actor, 'published_at' => now()]);
            $id = (int) DB::table('permit_rule_revisions')->where($key)->sole()->id;
            DB::table('permit_commissioning_settings')->insertOrIgnore(['id' => 1]);
            DB::table('permit_commissioning_settings')->where('id', 1)->update(['building_revision_id' => $id]);

            return $id;
        });
    }

    private function readyDefinition(int $id): object
    {
        $definition = $this->workflows()->find($id);
        $this->require($definition !== null, 'Publish an office workflow for Building Permit first.');
        $validator = app(ConfigurableWorkflowDefinition::class);
        $configured = $validator->validatePinned($definition->definition, $definition->definition_hash);
        $required = $validator->validate(file_get_contents(app_path('Domain/BusinessPermits/Definitions/office-permit.v1.yaml')));
        $this->require($configured['start'] === $required['start'] && $configured['steps'] == $required['steps'],
            'Use the standard office-coordination steps and transitions for this Building Permit slice.');
        $office = DB::table('permit_offices')->where('municipality_key', $definition->municipality_key)
            ->where('code', 'engineering')->where('active', true)->value('id');
        $this->require($office && app(OfficeTaskAssignments::class)->eligibleStaff($office), 'Assign an active Engineering officer to the workflow municipality.');
        $this->require(app(PermitCommissioning::class)->hasIndependentAssessmentActors(), 'Set up three independent assessment staff accounts.');
        $this->require(Product::where('sku', self::SKU)->where('type', 'virtual')->exists(), 'Create the Building Permit virtual product with SKU '.self::SKU.'.');

        return $definition;
    }

    /** @param array<string, string> $documents */
    public function submit(int $customer, string $actorName, array $details, array $documents): BusinessPermitApplication
    {
        return DB::transaction(function () use ($customer, $actorName, $details, $documents) {
            $revision = $this->selected();
            $this->require($revision && hash_equals($revision->fingerprint, hash('sha256', $revision->rules)), 'Commission Building Permit before accepting applications.');
            $rules = json_decode($revision->rules, true, flags: JSON_THROW_ON_ERROR);
            $this->require(($rules['kind'] ?? null) === 'building_development', 'Select a valid Building Permit revision.');
            $definition = $this->readyDefinition($rules['definition_id']);
            $this->require($definition->municipality_key === $revision->municipality_key, 'The Building Permit workflow must belong to the selected municipality.');
            $application = new BusinessPermitApplication($details);
            $application->forceFill(['customer_id' => $customer, 'fee_sku' => self::SKU, 'fee_name' => 'Building Permit'])->save();

            $hashes = [];
            foreach (self::DOCUMENTS as $kind => $label) {
                $bytes = $documents[$kind] ?? '';
                $this->validateDocument($kind, $bytes);
                $hashes[$kind] = hash('sha256', $bytes);
                DB::table('permit_building_documents')->insert([
                    'application_id' => $application->id, 'kind' => $kind,
                    'pdf_base64' => base64_encode($bytes), 'fingerprint' => $hashes[$kind],
                ]);
            }

            $effective = json_encode([
                'sku' => self::SKU, 'building' => ['document_hashes' => $hashes],
                'tasks' => [['office' => 'engineering', 'action' => 'Review building plans']],
                'fees' => ['engineering' => ['outcome' => 'fixed', 'minor' => $rules['fee_minor']]],
            ], JSON_THROW_ON_ERROR);
            DB::table('permit_application_rule_pins')->insert([
                'application_id' => $application->id, 'revision_id' => $revision->id, 'definition_id' => $definition->id,
                'fingerprint' => $revision->fingerprint, 'effective_rules' => $effective, 'effective_hash' => hash('sha256', $effective),
                'created_at' => now(),
            ]);
            app(ApplicationWorkflow::class)->submit($application->id, $customer, $actorName);

            return $application->refresh();
        });
    }

    public function validateDocument(string $kind, string $bytes): void
    {
        $this->require(isset(self::DOCUMENTS[$kind]) && strlen($bytes) <= 2 * 1024 * 1024
            && str_starts_with($bytes, '%PDF-') && str_contains(substr($bytes, -1024), '%%EOF'),
            'Attach a PDF of up to 2 MB for '.(self::DOCUMENTS[$kind] ?? 'the required document').'.');
    }

    public function document(int $application, string $kind, ?string $version = null): string
    {
        $hash = app(PermitRulePin::class)->find($application)['building']['document_hashes'][$kind] ?? null;
        $original = DB::table('permit_building_documents')->where('application_id', $application)->where('kind', $kind)->first();
        $bytes = $original ? base64_decode($original->pdf_base64, true) : false;
        abort_unless($hash && $bytes !== false && hash_equals($hash, hash('sha256', $bytes)), 404);
        if ($version === 'original') {
            return $bytes;
        }

        $replacements = DB::table('permit_building_document_corrections')
            ->where('application_id', $application)->where('kind', $kind)->whereNotNull('resubmitted_at')
            ->orderBy('id')->cursor();
        foreach ($replacements as $replacement) {
            $content = base64_decode($replacement->replacement_pdf_base64, true);
            abort_unless($content !== false && hash_equals($hash, $replacement->previous_hash)
                && hash_equals($replacement->replacement_hash, hash('sha256', $content)), 404);
            $hash = $replacement->replacement_hash;
            $bytes = $content;
            if ($version === (string) $replacement->id) {
                return $bytes;
            }
        }
        abort_if($version !== null, 404);

        return $bytes;
    }

    private function require(bool $condition, string $message): void
    {
        if (! $condition) {
            throw ValidationException::withMessages(['building' => $message]);
        }
    }
}
