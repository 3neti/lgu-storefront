<?php

namespace App\Domain\BusinessPermits;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Webkul\Product\Models\Product;

class BuildingPermits
{
    public const SKU = 'SERVICE-BUILDING-PERMIT';

    public const NAME = 'Building Permit';

    public const SLUG = 'building-permit';

    public const REVISION_COLUMN = 'building_revision_id';

    public const RULE_KIND = 'building_development';

    public const REQUIRED_PLAN = 'site_plan';

    public const REVIEW_ACTION = 'Review building plans';

    public const DOCUMENTS = [
        'site_plan' => 'Site plan',
        'proof_of_site_authority' => 'Proof of authority to build on the site',
        'construction_scope' => 'Construction scope and specifications',
    ];

    public const DEFAULT_DOCUMENTS = ['site_plan', 'proof_of_site_authority'];

    private const SERVICES = [
        self::SLUG => self::class,
        ExcavationPermits::SLUG => ExcavationPermits::class,
        DemolitionPermits::SLUG => DemolitionPermits::class,
    ];

    /** @return list<self> */
    public static function services(): array
    {
        return array_values(array_map(fn ($class) => app($class), self::SERVICES));
    }

    public static function forSlug(string $slug): ?self
    {
        return isset(self::SERVICES[$slug]) ? app(self::SERVICES[$slug]) : null;
    }

    public static function forSku(?string $sku): ?self
    {
        foreach (self::SERVICES as $class) {
            if ($class::SKU === $sku) {
                return app($class);
            }
        }

        return null;
    }

    /** @return array<string, string> */
    public static function storefrontEntries(): array
    {
        $entries = [];
        foreach (self::services() as $service) {
            if ($service->acceptingApplications()) {
                $entries[$service::SLUG] = $service->storefrontLabel();
            }
        }

        return $entries;
    }

    public function serviceKey(): string
    {
        return substr(static::SLUG, 0, -strlen('-permit'));
    }

    public function treasuryHoldMessage(): string
    {
        return 'Permit release is on hold for '.(static::SKU === ExcavationPermits::SKU ? 'an ' : 'a ').static::NAME.' Treasury correction.';
    }

    public static function requiredDocuments(object $revision): array
    {
        $rules = json_decode($revision->rules, true, flags: JSON_THROW_ON_ERROR);

        return array_intersect_key(static::DOCUMENTS, array_flip($rules['documents'] ?? static::DEFAULT_DOCUMENTS));
    }

    public function developmentEnabled(): bool
    {
        return app()->environment('local', 'testing') && ! app(PilotActivation::class)->current();
    }

    public static function hasServiceSettings(): bool
    {
        return Schema::hasTable('permit_service_settings');
    }

    public function commissioningAvailable(): bool
    {
        return $this->developmentEnabled() && (self::hasServiceSettings()
            || (static::REVISION_COLUMN && Schema::hasColumn('permit_commissioning_settings', static::REVISION_COLUMN)));
    }

    public function selected(): ?object
    {
        if (! $this->commissioningAvailable()) {
            return null;
        }

        $id = $this->settings()?->revision_id;
        if (! $id && static::REVISION_COLUMN && Schema::hasColumn('permit_commissioning_settings', static::REVISION_COLUMN)) {
            $id = DB::table('permit_commissioning_settings')->where('id', 1)->value(static::REVISION_COLUMN);
        }

        return $id ? DB::table('permit_rule_revisions')->whereNotNull('published_at')->find($id) : null;
    }

    private function settings(): ?object
    {
        return self::hasServiceSettings()
            ? DB::table('permit_service_settings')->where('service_key', static::SLUG)->first()
            : null;
    }

    public function storefrontLabel(): string
    {
        return $this->settings()?->storefront_label ?? static::NAME;
    }

    public function storefrontVisible(): bool
    {
        return (bool) ($this->settings()?->visible ?? true);
    }

    public function acceptingApplications(): bool
    {
        return $this->storefrontRevision() !== null;
    }

    public function storefrontRevision(): ?object
    {
        $revision = $this->selected();

        return $revision && $this->storefrontVisible() && Product::where('sku', static::SKU)->where('type', 'virtual')->exists()
            ? $revision : null;
    }

    public function workflows()
    {
        return DB::table('permit_workflow_definitions')->where('workflow', 'office_permit')->whereNotNull('published_at');
    }

    public function commission(int $definitionId, int $feeMinor, int $actor, ?array $documents = null, ?int $templateId = null, ?string $storefrontLabel = null, ?bool $visible = null): int
    {
        abort_unless($this->commissioningAvailable(), 404);
        $this->require(($storefrontLabel === null && $visible === null) || self::hasServiceSettings(), 'Apply the permit service settings migration before configuring the storefront.');
        $documents ??= static::DEFAULT_DOCUMENTS;
        $definition = $this->readyDefinition($definitionId);
        $this->require($feeMinor > 0 && $feeMinor <= 99999999999, 'Enter a positive development fee.');
        $this->require(in_array(static::REQUIRED_PLAN, $documents, true) && ! array_diff($documents, array_keys(static::DOCUMENTS)),
            'Include the '.strtolower(static::DOCUMENTS[static::REQUIRED_PLAN]).' and choose from the supported documents.');
        $template = $templateId ? DB::table('permit_pdf_templates')->whereNotNull('published_at')->find($templateId) : null;
        $this->require(! $templateId || $template, 'Publish the '.static::NAME.' template before selecting it.');
        $configuration = ['kind' => static::RULE_KIND, 'definition_id' => $definitionId, 'fee_minor' => $feeMinor];
        $documents = array_values(array_intersect(array_keys(static::DOCUMENTS), $documents));
        if ($documents !== static::DEFAULT_DOCUMENTS) {
            $configuration['documents'] = $documents;
        }
        if ($template) {
            $configuration['template'] = [
                'id' => $template->id, 'background_hash' => $template->background_hash, 'field_map_hash' => $template->field_map_hash,
            ];
        }
        $rules = json_encode($configuration, JSON_THROW_ON_ERROR);
        $key = ['municipality_key' => $definition->municipality_key, 'fingerprint' => hash('sha256', $rules)];

        return DB::transaction(function () use ($key, $rules, $actor, $storefrontLabel, $visible) {
            DB::table('permit_rule_revisions')->insertOrIgnore($key + ['rules' => $rules, 'published_by' => $actor, 'published_at' => now()]);
            $id = (int) DB::table('permit_rule_revisions')->where($key)->sole()->id;
            if (self::hasServiceSettings()) {
                DB::table('permit_service_settings')->insertOrIgnore([
                    'service_key' => static::SLUG, 'revision_id' => $id,
                    'storefront_label' => $storefrontLabel ?? static::NAME, 'visible' => $visible ?? true,
                ]);
                DB::table('permit_service_settings')->where('service_key', static::SLUG)->update(
                    ['revision_id' => $id] + array_filter(['storefront_label' => $storefrontLabel, 'visible' => $visible], fn ($value) => $value !== null)
                );
            } else {
                DB::table('permit_commissioning_settings')->insertOrIgnore(['id' => 1]);
                DB::table('permit_commissioning_settings')->where('id', 1)->update([static::REVISION_COLUMN => $id]);
            }

            return $id;
        });
    }

    private function readyDefinition(int $id): object
    {
        $definition = $this->workflows()->find($id);
        $this->require($definition !== null, 'Publish an office workflow for '.static::NAME.' first.');
        $validator = app(ConfigurableWorkflowDefinition::class);
        $configured = $validator->validatePinned($definition->definition, $definition->definition_hash);
        $required = $validator->validate(file_get_contents(app_path('Domain/BusinessPermits/Definitions/office-permit.v1.yaml')));
        $lifecycle = array_map(fn ($step) => array_diff_key($step, ['guarded_transitions' => true]), $configured['steps']);
        $this->require($configured['start'] === $required['start'] && $lifecycle == $required['steps'],
            'Use the standard office-coordination steps and transitions for '.static::NAME.'.');
        $office = DB::table('permit_offices')->where('municipality_key', $definition->municipality_key)
            ->where('code', 'engineering')->where('active', true)->value('id');
        $this->require($office && app(OfficeTaskAssignments::class)->eligibleStaff($office), 'Assign an active Engineering officer to the workflow municipality.');
        $this->require(app(PermitCommissioning::class)->hasIndependentAssessmentActors(), 'Set up three independent assessment staff accounts.');
        $this->require(Product::where('sku', static::SKU)->where('type', 'virtual')->exists(), 'Create the '.static::NAME.' virtual product with SKU '.static::SKU.'.');

        return $definition;
    }

    /** @param array<string, string> $documents */
    public function submit(int $customer, string $actorName, array $details, array $documents, ?int $revisionId = null): BusinessPermitApplication
    {
        return DB::transaction(function () use ($customer, $actorName, $details, $documents, $revisionId) {
            $revision = $this->selected();
            $this->require($this->storefrontVisible(), 'This permit service is closed for new applications.');
            $this->require($revision && hash_equals($revision->fingerprint, hash('sha256', $revision->rules)), 'Commission '.static::NAME.' before accepting applications.');
            $this->require(! $revisionId || (int) $revision->id === $revisionId, static::NAME.' requirements changed. Review the current requirements and attach your PDFs again.');
            $rules = json_decode($revision->rules, true, flags: JSON_THROW_ON_ERROR);
            $this->require(($rules['kind'] ?? null) === static::RULE_KIND, 'Select a valid '.static::NAME.' revision.');
            $definition = $this->readyDefinition($rules['definition_id']);
            $this->require($definition->municipality_key === $revision->municipality_key, 'The '.static::NAME.' workflow must belong to the selected municipality.');
            $application = new BusinessPermitApplication($details);
            $application->forceFill(['customer_id' => $customer, 'fee_sku' => static::SKU, 'fee_name' => static::NAME])->save();

            $hashes = [];
            foreach (static::requiredDocuments($revision) as $kind => $label) {
                $bytes = $documents[$kind] ?? '';
                $this->validateDocument($kind, $bytes);
                $hashes[$kind] = hash('sha256', $bytes);
                DB::table('permit_building_documents')->insert([
                    'application_id' => $application->id, 'kind' => $kind,
                    'pdf_base64' => base64_encode($bytes), 'fingerprint' => $hashes[$kind],
                ]);
            }

            $effective = json_encode([
                'sku' => static::SKU, 'building' => ['document_hashes' => $hashes] + array_intersect_key($rules, ['template' => true]),
                'tasks' => [['office' => 'engineering', 'action' => static::REVIEW_ACTION]],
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
        $this->require(isset(static::DOCUMENTS[$kind]) && strlen($bytes) <= 2 * 1024 * 1024
            && str_starts_with($bytes, '%PDF-') && str_contains(substr($bytes, -1024), '%%EOF'),
            'Attach a PDF of up to 2 MB for '.(static::DOCUMENTS[$kind] ?? 'the required document').'.');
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
