<?php

namespace App\Domain\BusinessPermits;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Webkul\User\Models\Admin;

class PermitCommissioning
{
    public const MODES = [
        'self_service' => 'Self-service',
        'single_officer' => 'Single officer',
        'multiple_officers' => 'Multiple officers',
    ];

    public function settings(): ?object
    {
        return DB::table('permit_commissioning_settings')->find(1);
    }

    public function selection(string $sku): ?array
    {
        $published = $this->settings()?->published;
        if (! $published) {
            return null;
        }

        $settings = json_decode($published, true, flags: JSON_THROW_ON_ERROR);

        return $settings['overrides'][$sku] ?? $settings['default'];
    }

    public function skus(): array
    {
        $skus = array_keys($this->classificationNames());
        sort($skus, SORT_STRING);

        return $skus;
    }

    public function classificationNames(): array
    {
        return app(PermitClassifications::class)->names() + $this->catalogue()->orderBy('id')->get(['sku', 'name'])
            ->unique('sku')->mapWithKeys(fn ($row) => [$row->sku => filled($row->name)
                ? preg_replace("/\AMayor[’']s Permit Fee\s*—\s*/u", '', $row->name)
                : $row->sku])->all();
    }

    private function catalogue(): Builder
    {
        return DB::table('product_flat')->where('sku', 'like', 'MAYOR-%')
            ->where('status', 1)->where('visible_individually', 1);
    }

    public function review(array $draft, int $actor): void
    {
        DB::transaction(function () use ($draft, $actor) {
            DB::table('permit_commissioning_settings')->insertOrIgnore(['id' => 1]);
            DB::table('permit_commissioning_settings')->where('id', 1)->update([
                'draft' => json_encode($draft, JSON_THROW_ON_ERROR),
                'review_token' => bin2hex(random_bytes(32)), 'reviewed_by' => $actor,
            ]);
        });
    }

    public function publish(string $token, int $actor): void
    {
        DB::transaction(function () use ($token, $actor) {
            $row = DB::table('permit_commissioning_settings')->lockForUpdate()->find(1);
            if (! $row || ! $row->review_token || (int) $row->reviewed_by !== $actor || ! hash_equals($row->review_token, $token)) {
                throw ValidationException::withMessages(['publish' => 'Review the current draft before publishing.']);
            }

            $errors = $this->readiness(json_decode($row->draft, true, flags: JSON_THROW_ON_ERROR));
            if ($errors) {
                throw ValidationException::withMessages(['publish' => $errors]);
            }
            DB::table('permit_commissioning_settings')->where('id', 1)->update([
                'published' => $row->draft, 'published_by' => $actor, 'published_at' => now(),
                'draft' => null, 'review_token' => null, 'reviewed_by' => null,
            ]);
        });
    }

    /** @return list<string> */
    public function readiness(array $settings): array
    {
        $errors = [];
        $skus = $this->skus();
        $overrides = $settings['overrides'];
        foreach (array_diff(array_keys($overrides), $skus) as $sku) {
            $errors[] = "Override {$sku} is no longer an active permit classification.";
        }
        $selections = $overrides + array_fill_keys(array_diff($skus, array_keys($overrides)), $settings['default']);
        foreach ($selections ?: ['Default' => $settings['default']] as $sku => $selection) {
            $error = $this->selectionError($sku, $selection);
            if ($error) {
                $errors[] = "{$sku}: {$error}";
            }
        }

        return array_values(array_unique($errors));
    }

    private function selectionError(string $sku, array $selection): ?string
    {
        if ($selection['mode'] === 'single_officer') {
            return 'Single-officer execution is unavailable. The current staff workflow requires independent assessment decisions.';
        }

        $definition = DB::table('permit_workflow_definitions')->find($selection['definition_id']);
        $allowed = $selection['mode'] === 'self_service' ? ['instant_permit'] : ['staff_permit', 'office_permit'];
        if (! $definition || ! $definition->published_at || ! in_array($definition->workflow, $allowed, true)) {
            return 'Select a published definition for this mode.';
        }

        try {
            app(ConfigurableWorkflowDefinition::class)->validatePinned($definition->definition, $definition->definition_hash);
            app(StaffWorkflowEvidenceValidator::class)->validate($definition->definition);
        } catch (\RuntimeException $exception) {
            return 'The selected definition failed integrity or evidence validation.';
        }

        if ($selection['mode'] === 'self_service') {
            $policy = config('permit-workflow.instant', [])[$sku] ?? [];
            if ((int) ($policy['definition_id'] ?? 0) !== (int) $definition->id) {
                return 'Configure an authorized fixed-fee checkout policy for this SKU and definition.';
            }

            if (isset($policy['system_actor']) !== ((int) $definition->version >= 2)) {
                return 'The configured actor requires a matching instant definition version.';
            }

            return $this->instantReadiness($policy);
        }

        if (! $this->hasIndependentAssessmentActors()) {
            return 'Assign assessment preparation, verification, and approval to three distinct active staff accounts.';
        }

        if ($definition->workflow === 'office_permit'
            && ! DB::table('permit_offices as offices')->join('permit_office_memberships as memberships', 'memberships.office_id', '=', 'offices.id')
                ->join('admins', 'admins.id', '=', 'memberships.admin_id')->where('offices.municipality_key', $definition->municipality_key)
                ->where('offices.code', 'bplo')->where('offices.active', true)->where('memberships.active', true)->where('admins.status', true)->exists()) {
            return 'Assign an active BPLO member for this municipality.';
        }

        return null;
    }

    public function instantReadiness(array $policy): ?string
    {
        try {
            $policy = InstantCheckout::validatePolicy($policy);
        } catch (ValidationException $exception) {
            return $exception->validator->errors()->first();
        }
        if (! isset($policy['system_actor']) && DB::table('admins')->where('status', true)->whereIn('id', [$policy['preparer'], $policy['verifier'], $policy['approver']])->count() !== 3) {
            return 'Configure three distinct active automation accounts for the current instant profile.';
        }
        if (! app(XChangePartnerClient::class)->enabled()) {
            return 'Configure QR Ph for this deployment.';
        }
        if (! DB::table('permit_receipt_stock')->where('pool', $policy['pool'])->whereNull('receipt_id')
            ->whereNotExists(fn ($query) => $query->selectRaw('1')->from('business_permit_receipts')->whereColumn('receipt_number', 'permit_receipt_stock.number'))->exists()) {
            return 'Load available official receipt stock for this policy.';
        }

        return null;
    }

    public function hasIndependentAssessmentActors(): bool
    {
        $staff = Admin::query()->with('role')->where('status', true)->get();
        $permissions = ['permit-assessments', 'permit-assessments.verify', 'permit-assessments.approve'];
        $candidates = [];
        foreach ($permissions as $permission) {
            $candidates[] = $staff->filter(fn ($admin) => $admin->role && ($admin->role->permission_type === 'all'
                || in_array($permission, $admin->role->permissions ?? [], true)))->modelKeys();
        }
        foreach ($candidates[0] as $preparer) {
            foreach ($candidates[1] as $verifier) {
                if ($preparer !== $verifier && array_diff($candidates[2], [$preparer, $verifier])) {
                    return true;
                }
            }
        }

        return false;
    }
}
