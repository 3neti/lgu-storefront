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
        return app()->environment('local', 'testing') && (int) config('permit-workflow.renewal_revision_id') > 0;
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
            $businesses = $snapshot['fixed_business_fees']['businesses'] ?? [$snapshot['fee_sku']];
            $labels = $snapshot['fixed_business_fees']['business_labels'] ?? [$snapshot['fee_name']];
            $renewal = new BusinessPermitApplication(array_intersect_key($snapshot, PermitDeclaration::DETAILS));
            $renewal->forceFill([
                'customer_id' => $customerId,
                'renews_issuance_id' => $issuance->id,
                'fee_sku' => $businesses[0],
                'fee_name' => $labels[0],
                'classification_selection' => array_combine($businesses, $labels),
            ])->save();

            return $renewal;
        });
    }

    public function signedInputs(BusinessPermitApplication $application): array
    {
        $receiptData = Validator::make([
            'renewal_receipts_year' => $application->renewal_receipts_year,
            'renewal_receipts_minor' => $application->renewal_receipts_minor,
        ], [
            'renewal_receipts_year' => ['required', 'integer', 'digits:4', 'max:'.now()->year],
            'renewal_receipts_minor' => ['required', 'integer', 'min:0', 'max:999999999999'],
        ], [
            'renewal_receipts_minor.required' => 'Enter gross receipts before signing the renewal.',
        ])->validate();
        $issuance = DB::table('business_permit_issuances')->find($application->renews_issuance_id);
        abort_unless($issuance, 404);

        return [
            'issuance_id' => (int) $issuance->id, 'permit_number' => $issuance->permit_number,
            'receipts_year' => (int) $receiptData['renewal_receipts_year'],
            'declared_receipts_minor' => (int) $receiptData['renewal_receipts_minor'],
        ];
    }

    public function pin(BusinessPermitApplication $application, array $declaration): void
    {
        $revision = $this->enabled() ? DB::table('permit_rule_revisions')
            ->whereNotNull('published_at')->find((int) config('permit-workflow.renewal_revision_id')) : null;
        if (! $revision || ! hash_equals($revision->fingerprint, hash('sha256', $revision->rules))) {
            throw ValidationException::withMessages(['renewal' => 'Select a published development renewal fee revision.']);
        }
        $rules = json_decode($revision->rules, true, flags: JSON_THROW_ON_ERROR);
        $schedule = $rules['skus'][$application->fee_sku] ?? null;
        if (($rules['kind'] ?? null) !== 'renewal_development' || ! $schedule || count($application->classification_selection) !== 1) {
            throw ValidationException::withMessages(['renewal' => 'This development schedule supports one configured activity per renewal.']);
        }
        $definition = DB::table('permit_workflow_definitions')->where('workflow', 'staff_permit')
            ->where('municipality_key', $revision->municipality_key)->whereNotNull('published_at')
            ->find($rules['definition_id'] ?? 0);
        if (! $definition) {
            throw ValidationException::withMessages(['renewal' => 'Select a published staff workflow for this renewal revision.']);
        }

        $signed = DB::table('permit_declarations')->where('application_id', $application->id)->sole();
        $input = $declaration['renewal'];
        try {
            $assessment = $this->calculator->calculate($input['declared_receipts_minor'], $schedule['schedule'], $schedule['other_fees'] ?? []);
        } catch (DomainException|InvalidArgumentException $exception) {
            throw ValidationException::withMessages(['renewal' => $exception->getMessage()]);
        }
        if ($assessment['total_minor'] <= 0 || $assessment['total_minor'] > 999_999_999_999) {
            throw ValidationException::withMessages(['renewal' => 'The calculated assessment total is outside the supported range.']);
        }
        $lines = [];
        foreach ($assessment['lines'] as $code => $line) {
            $minor = $line['amount_minor'];
            if ($minor > 0) {
                $lines['Renewal fee / '.$code] = [
                    'description' => $line['label'],
                    'amount' => sprintf('%d.%02d', intdiv($minor, 100), $minor % 100),
                ];
            }
        }
        $snapshot = json_encode([
            'sku' => $application->fee_sku, 'tasks' => [], 'business_labels' => array_values($application->classification_selection),
            'renewal' => $input + ['declaration_fingerprint' => $signed->fingerprint, 'calculation' => $assessment],
            'renewal_lines' => $lines,
        ], JSON_THROW_ON_ERROR);
        DB::table('permit_application_rule_pins')->insert([
            'application_id' => $application->id, 'revision_id' => $revision->id, 'definition_id' => $definition->id,
            'fingerprint' => $revision->fingerprint, 'effective_rules' => $snapshot,
            'effective_hash' => hash('sha256', $snapshot), 'created_at' => now(),
        ]);
    }
}
