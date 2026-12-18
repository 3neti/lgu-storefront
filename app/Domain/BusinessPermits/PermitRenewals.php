<?php

namespace App\Domain\BusinessPermits;

use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

final class PermitRenewals
{
    public function __construct(private RenewalAssessmentCalculator $calculator) {}

    public function enabled(): bool
    {
        return app()->environment('local', 'testing') && $this->selectedRevisionId() !== null;
    }

    public function selectedRevisionId(): ?int
    {
        $id = DB::table('permit_commissioning_settings')->where('id', 1)->value('renewal_revision_id')
            ?? config('permit-workflow.renewal_revision_id');

        return $id ? (int) $id : null;
    }

    public function releasedIssuance(int $applicationId): ?object
    {
        return DB::table('business_permit_issuances as issuance')
            ->join('business_permit_authorizations as authorization', 'authorization.id', '=', 'issuance.authorization_id')
            ->where('authorization.application_id', $applicationId)->whereNotNull('authorization.released_at')
            ->first(['issuance.id', 'issuance.permit_number']);
    }

    public function start(int $applicationId, int $customerId): BusinessPermitApplication
    {
        abort_unless($this->enabled(), 404);

        return DB::transaction(function () use ($applicationId, $customerId) {
            $source = BusinessPermitApplication::query()->where('customer_id', $customerId)->lockForUpdate()->findOrFail($applicationId);
            abort_if(BuildingPermits::forSku($source->fee_sku) !== null, 404);
            $issuance = $this->releasedIssuance($source->id);
            abort_unless($issuance, 404);
            $existing = BusinessPermitApplication::query()->where('renews_issuance_id', $issuance->id)->first();
            if ($existing) {
                abort_unless($existing->customer_id === $customerId, 404);

                return $existing;
            }

            $assessment = DB::table('business_permit_assessments')->where('application_id', $source->id)
                ->where('status', 'approved')->first(['snapshot_data', 'approved_hash']);
            if (! $assessment?->snapshot_data || ! hash_equals($assessment->approved_hash ?? '', hash('sha256', $assessment->snapshot_data))) {
                throw ValidationException::withMessages(['renewal' => 'The issued permit has no verifiable assessment to carry forward.']);
            }

            $snapshot = json_decode($assessment->snapshot_data, true, flags: JSON_THROW_ON_ERROR);
            $activities = $snapshot['renewal']['activities'] ?? array_combine(
                $snapshot['fixed_business_fees']['businesses'] ?? [$snapshot['fee_sku']],
                $snapshot['fixed_business_fees']['business_labels'] ?? [$snapshot['fee_name']],
            );

            return $this->newDraft($snapshot, $activities, $customerId, ['renews_issuance_id' => $issuance->id]);
        });
    }

    public function startImported(int $prior, int $customerId): BusinessPermitApplication
    {
        abort_unless($this->enabled(), 404);

        return DB::transaction(function () use ($prior, $customerId) {
            $source = DB::table('permit_prior_imports')->where('customer_id', $customerId)->lockForUpdate()->find($prior);
            abort_unless($source, 404);
            $existing = BusinessPermitApplication::query()->where('renews_prior_import_id', $source->id)->first();
            if ($existing) {
                abort_unless((int) $existing->customer_id === $customerId, 404);

                return $existing;
            }

            return $this->newDraft(
                json_decode($source->details, true, flags: JSON_THROW_ON_ERROR),
                array_column(json_decode($source->activities, true, flags: JSON_THROW_ON_ERROR), 'name', 'code'),
                $customerId,
                ['renews_prior_import_id' => $source->id],
            );
        });
    }

    private function newDraft(array $details, array $activities, int $customerId, array $source): BusinessPermitApplication
    {
        $renewal = new BusinessPermitApplication(array_intersect_key($details, PermitDeclaration::DETAILS));
        $renewal->forceFill($source + [
            'customer_id' => $customerId,
            'fee_sku' => array_key_first($activities),
            'fee_name' => reset($activities),
            'classification_selection' => $activities,
        ])->save();

        return $renewal;
    }

    public function priorEvidence(object $application): ?array
    {
        if ($application->renews_prior_import_id ?? null) {
            $prior = DB::table('permit_prior_imports')->where('customer_id', $application->customer_id)->find($application->renews_prior_import_id);

            return $prior ? ['prior_import_id' => (int) $prior->id, 'permit_number' => $prior->permit_number] : null;
        }

        $prior = DB::table('business_permit_issuances as issuance')
            ->join('business_permit_authorizations as authorization', 'authorization.id', '=', 'issuance.authorization_id')
            ->join('business_permit_applications as prior_application', 'prior_application.id', '=', 'authorization.application_id')
            ->where('issuance.id', $application->renews_issuance_id)->whereNotNull('authorization.released_at')
            ->where('prior_application.customer_id', $application->customer_id)
            ->whereColumn('authorization.permit_number', 'issuance.permit_number')
            ->first(['issuance.id', 'issuance.permit_number']);

        return $prior ? ['issuance_id' => (int) $prior->id, 'permit_number' => $prior->permit_number] : null;
    }

    public function signedInputs(BusinessPermitApplication $application): array
    {
        $activities = $application->renewalActivities();
        $paired = count($activities) > 1;
        $input = ['receipts_year' => $application->renewal_receipts_year];
        $rules = ['receipts_year' => ['required', 'integer', 'digits:4', 'max:'.now()->year]];
        $amountRule = ['required', 'integer', 'min:0', 'max:999999999999'];
        if ($paired) {
            $input['activity_receipts_minor'] = array_replace(
                array_fill_keys(array_keys($activities), null),
                $application->renewal_activity_receipts ?? [],
            );
            $rules['activity_receipts_minor'] = ['required', 'array:'.implode(',', array_keys($activities))];
            $rules['activity_receipts_minor.*'] = $amountRule;
        } else {
            $input['renewal_receipts_minor'] = $application->renewal_receipts_minor;
            $rules['renewal_receipts_minor'] = $amountRule;
        }
        $validated = Validator::make($input, $rules, [
            'activity_receipts_minor.*.required' => 'Enter gross receipts for each line of business before signing.',
            'renewal_receipts_minor.required' => 'Enter gross receipts before signing the renewal.',
        ])->validate();
        $amounts = $paired
            ? ['activity_receipts_minor' => $validated['activity_receipts_minor'], 'activities' => $activities]
            : ['declared_receipts_minor' => $validated['renewal_receipts_minor']];

        $prior = $this->priorEvidence($application);
        abort_unless($prior, 404);

        return $prior + ['receipts_year' => (int) $validated['receipts_year']] + $amounts;
    }

    public function publishedConfiguration(?int $revisionId): array
    {
        $revision = app()->environment('local', 'testing') && $revisionId ? DB::table('permit_rule_revisions')
            ->whereNotNull('published_at')->find($revisionId) : null;
        if (! $revision || ! hash_equals($revision->fingerprint, hash('sha256', $revision->rules))) {
            throw ValidationException::withMessages(['renewal' => 'Select a published development renewal fee revision.']);
        }
        $rules = json_decode($revision->rules, true, flags: JSON_THROW_ON_ERROR);
        if (($rules['kind'] ?? null) !== 'renewal_development') {
            throw ValidationException::withMessages(['renewal' => 'Select a published development renewal fee revision.']);
        }
        $definition = DB::table('permit_workflow_definitions')->where('workflow', 'staff_permit')
            ->where('municipality_key', $revision->municipality_key)->whereNotNull('published_at')
            ->find($rules['definition_id'] ?? 0);
        if (! $definition) {
            throw ValidationException::withMessages(['renewal' => 'Select a published staff workflow for this renewal revision.']);
        }

        return [$revision, $definition, $rules];
    }

    public function pin(BusinessPermitApplication $application, array $declaration): void
    {
        $amending = $application->status === ApplicationStatus::ChangesRequested;
        $pinned = $amending ? app(PermitRulePin::class)->find($application->id) : null;
        $revisionId = $amending ? ($pinned['revision_id'] ?? null) : $this->selectedRevisionId();
        [$revision, $definition, $rules] = $this->publishedConfiguration($revisionId);

        $signed = DB::table('permit_declarations')->where('application_id', $application->id)->latest('id')->firstOrFail();
        $input = $declaration['renewal'];
        try {
            [$assessment, $lines] = $this->price($application->renewalActivities(), $input, $rules);
        } catch (DomainException|InvalidArgumentException $exception) {
            throw ValidationException::withMessages(['renewal' => $exception->getMessage()]);
        }
        if ($assessment['total_minor'] <= 0 || $assessment['total_minor'] > 999_999_999_999) {
            throw ValidationException::withMessages(['renewal' => 'The calculated assessment total is outside the supported range.']);
        }
        $snapshot = json_encode([
            'sku' => $application->fee_sku, 'tasks' => [], 'business_labels' => array_values($application->renewalActivities()),
            'renewal' => $input + ['declaration_fingerprint' => $signed->fingerprint, 'calculation' => $assessment],
            'renewal_lines' => $lines,
        ], JSON_THROW_ON_ERROR);
        $pin = ['effective_rules' => $snapshot, 'effective_hash' => hash('sha256', $snapshot)];
        if ($amending) {
            DB::table('permit_application_rule_pins')->where('application_id', $application->id)->update($pin);
        } else {
            DB::table('permit_application_rule_pins')->insert($pin + [
                'application_id' => $application->id, 'revision_id' => $revision->id, 'definition_id' => $definition->id,
                'fingerprint' => $revision->fingerprint, 'created_at' => now(),
            ]);
        }
    }

    public function price(array $activities, array $input, array $rules): array
    {
        $paired = count($activities) > 1;
        $skus = array_keys($activities);
        sort($skus);
        $pair = $paired ? ($rules['activity_groups'][implode('+', $skus)] ?? null) : null;
        if (($paired && $pair === null) || array_diff_key($activities, $rules['skus'] ?? [])) {
            throw new DomainException('The published revision does not cover these renewal activities together.');
        }

        $shared = $pair['premises_fees'] ?? [];
        $breakdown = [];
        $lines = [];
        $total = 0;
        foreach ($activities as $sku => $label) {
            $schedule = $rules['skus'][$sku];
            $fees = $schedule['other_fees'] ?? [];
            // In a group, its explicit premises fee replaces activity fees with the same code.
            $calculation = $this->calculator->calculate(
                $paired ? $input['activity_receipts_minor'][$sku] : $input['declared_receipts_minor'],
                $schedule['schedule'],
                array_diff_key($fees, $shared),
            );
            $breakdown[$sku] = $calculation;
            $total += $calculation['total_minor'];
            foreach ($calculation['lines'] as $code => $line) {
                $key = $paired ? $sku.' / '.$code : $code;
                $this->addCharge($lines, $key, $code, $line, $paired ? $label : null);
            }
        }
        foreach ($shared as $code => $line) {
            if ($code === 'business-tax' || ! is_int($line['amount_minor'] ?? null) || $line['amount_minor'] < 0
                || ! is_string($line['label'] ?? null) || $line['label'] === '') {
                throw new DomainException('Invalid shared premises fee in the published renewal revision.');
            }
            $total += $line['amount_minor'];
            $this->addCharge($lines, 'premises / '.$code, $code, $line, 'Shared premises');
        }

        return [$paired ? ['activities' => $breakdown, 'premises_fees' => $shared, 'total_minor' => $total] : reset($breakdown), $lines];
    }

    private function addCharge(array &$lines, string $key, string $code, array $line, ?string $scope): void
    {
        $minor = $line['amount_minor'];
        if ($minor > 0) {
            $lines['Renewal fee / '.$key] = [
                'description' => $line['label'].($scope === null ? '' : ' · '.$scope),
                'amount' => sprintf('%d.%02d', intdiv($minor, 100), $minor % 100),
                'product_sku' => 'DEV-RENEWAL-'.strtoupper($code),
            ];
        }
    }
}
