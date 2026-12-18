<?php

namespace App\Domain\BusinessPermits;

use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class PermitReleaseWorkflow
{
    public function __construct(private PaymentWorkflow $payments) {}

    public function authorize(int $applicationId, string $reference, bool $requirementsConfirmed, int $staffId, string $staffName): int
    {
        $reference = trim($reference);
        Validator::make(['authorization_reference' => $reference, 'requirements_confirmed' => $requirementsConfirmed], [
            'authorization_reference' => ['required', 'string', 'max:255'], 'requirements_confirmed' => ['accepted'],
        ])->validate();

        return DB::transaction(function () use ($applicationId, $reference, $staffId, $staffName) {
            $evidence = $this->evidence($applicationId);
            $existing = DB::table('business_permit_authorizations')->where('application_id', $applicationId)->first();
            if ($existing) {
                if ($existing->authorization_reference !== $reference || ! hash_equals($existing->evidence_hash, $evidence['hash'])) {
                    throw ValidationException::withMessages(['authorization' => 'Authorization already exists or its supporting evidence has changed.']);
                }

                return $existing->id;
            }

            $id = DB::table('business_permit_authorizations')->insertGetId([
                'application_id' => $applicationId, 'receipt_id' => $evidence['receipt_id'], 'authorization_reference' => $reference,
                'evidence_hash' => $evidence['hash'], 'authorized_by' => $staffId, 'authorized_by_name' => $staffName, 'authorized_at' => now(),
            ]);
            app(StaffWorkflowExecution::class)->record((int) $applicationId, 'authorize_permit', 'authorized', $id);

            return $id;
        });
    }

    public function release(int $applicationId, string $permitNumber, string $releasedTo, int $staffId, string $staffName): void
    {
        $permitNumber = strtoupper(trim($permitNumber));
        $releasedTo = trim($releasedTo);
        Validator::make(['permit_number' => $permitNumber, 'released_to' => $releasedTo], [
            'permit_number' => ['required', 'string', 'max:100', 'regex:/\A[A-Z0-9][A-Z0-9\/-]*\z/'], 'released_to' => ['required', 'string', 'max:255'],
        ])->validate();

        try {
            DB::transaction(function () use ($applicationId, $permitNumber, $releasedTo, $staffId, $staffName) {
                $evidence = $this->evidence($applicationId);
                $authorization = DB::table('business_permit_authorizations')->where('application_id', $applicationId)->lockForUpdate()->first();
                if (! $authorization || (int) $authorization->receipt_id !== $evidence['receipt_id'] || ! hash_equals($authorization->evidence_hash, $evidence['hash'])) {
                    throw ValidationException::withMessages(['release' => 'A matching authorization and unchanged supporting evidence are required.']);
                }
                if ($authorization->released_at) {
                    if ($authorization->permit_number !== $permitNumber || $authorization->released_to !== $releasedTo) {
                        throw ValidationException::withMessages(['release' => 'This permit has already been released with different details.']);
                    }

                    return;
                }
                $issuance = DB::table('business_permit_issuances')->where('authorization_id', $authorization->id)->first();
                if (! $issuance || $issuance->permit_number !== $permitNumber) {
                    throw ValidationException::withMessages(['release' => 'An issued permit with the same permit number is required before release.']);
                }
                $pdf = base64_decode($issuance->pdf_base64, true);
                if (! is_string($pdf) || ! str_starts_with($pdf, '%PDF-') || ! hash_equals($issuance->pdf_hash, hash('sha256', $pdf))) {
                    throw ValidationException::withMessages(['release' => 'The issued permit document failed its integrity check.']);
                }
                if (DB::table('business_permit_authorizations')->where('permit_number', $permitNumber)->exists()) {
                    throw ValidationException::withMessages(['permit_number' => 'This permit number is already recorded.']);
                }
                DB::table('business_permit_authorizations')->where('id', $authorization->id)->update([
                    'permit_number' => $permitNumber, 'released_to' => $releasedTo, 'released_by' => $staffId,
                    'released_by_name' => $staffName, 'released_at' => now(),
                ]);
                app(StaffWorkflowExecution::class)->record($applicationId, 'release_permit', 'released', (int) $authorization->id);
            });
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['permit_number' => 'This permit number is already recorded.']);
        }
    }

    /** @return array{application: object, authorization: object, receipt: object, receipts: array, priorPermitNumber: ?string} */
    public function documentData(int $applicationId): array
    {
        return DB::transaction(function () use ($applicationId) {
            $evidence = $this->evidence($applicationId);
            $authorization = DB::table('business_permit_authorizations')->where('application_id', $applicationId)->first();
            if (! $authorization || (int) $authorization->receipt_id !== $evidence['receipt_id'] || ! hash_equals($authorization->evidence_hash, $evidence['hash'])) {
                throw ValidationException::withMessages(['document' => 'A matching authorization and unchanged supporting evidence are required.']);
            }

            $application = DB::table('business_permit_applications')->where('id', $applicationId)->first();
            $pin = app(PermitRulePin::class)->find($applicationId);
            if ($correction = $pin['correction'] ?? null) {
                $application->fee_sku = $correction->corrected_sku;
                $application->fee_name = $correction->corrected_name;
            }

            return [
                'application' => $application,
                'businessLines' => ($pin['business_labels'] ?? []) ?: [$application->fee_name],
                'authorization' => $authorization,
                'receipt' => $evidence['receipts'][0],
                'receipts' => $evidence['receipts'],
                'priorPermitNumber' => $evidence['prior_permit_number'],
                'buildingTreasuryCorrection' => $evidence['building_treasury_correction'],
            ];
        });
    }

    /** @return array{receipt_id: int, hash: string, receipts: array, prior_permit_number: ?string, building_treasury_correction: ?array} */
    private function evidence(int $applicationId): array
    {
        $application = DB::table('business_permit_applications')->where('id', $applicationId)->lockForUpdate()->first();
        abort_unless($application, 404);
        $isRenewal = $application->renews_issuance_id || ($application->renews_prior_import_id ?? null);
        $project = BuildingPermits::forSku($application->fee_sku);
        if (($isRenewal || $project) && app(RenewalTreasuryAdjustments::class)->holdsRelease($applicationId)) {
            throw ValidationException::withMessages(['authorization' => $project
                ? 'Permit release is on hold for '.($project::SKU === ExcavationPermits::SKU ? 'an ' : 'a ').$project::NAME.' Treasury correction.'
                : 'Permit release is on hold for a Treasury renewal correction.']);
        }
        if ($application->status !== 'reviewed') {
            throw ValidationException::withMessages(['authorization' => 'A reviewed application is required.']);
        }
        $payment = DB::table('business_permit_payment_requests as payments')->join('business_permit_assessments as assessments', 'assessments.id', '=', 'payments.assessment_id')
            ->where('assessments.application_id', $applicationId)->where('assessments.status', 'approved')->select('payments.*')->first();
        if (! $payment) {
            throw ValidationException::withMessages(['authorization' => 'A provider-confirmed payment and recorded official receipt are required.']);
        }
        $this->payments->validateCurrent($payment);
        $collection = DB::table('business_permit_collections')->where('payment_id', $payment->id)->first();
        if (! $collection || $payment->status !== 'provider_confirmed' || ! $payment->provider_confirmed_at || ! $payment->provider_checked_at || ! $payment->attempt_reference
            || $payment->currency !== 'PHP' || (int) $payment->amount_minor <= 0 || (int) $payment->provider_target_minor !== (int) $payment->amount_minor || (int) $payment->provider_collected_minor !== (int) $payment->amount_minor
            || (int) $collection->amount_minor !== (int) $payment->amount_minor || $collection->currency !== $payment->currency || ! hash_equals($collection->assessment_hash, $payment->assessment_hash) || $collection->provider_reference !== $payment->external_reference) {
            throw ValidationException::withMessages(['authorization' => 'A matching recorded official receipt and fully confirmed collection are required.']);
        }
        $receipts = ReceiptGroups::complete($collection, $payment)->values();
        $receipt = $receipts->first();
        $snapshot = [$application->id, $application->customer_id, $application->business_name, $application->owner_name, $application->business_address, $application->nature_of_business, $application->fee_sku, $application->fee_name,
            $payment->id, $payment->assessment_hash, $payment->amount_minor, $payment->currency, $payment->external_reference, $payment->attempt_reference, $collection->id, $receipt->id, $receipt->receipt_number, $receipt->receipt_date];

        if ($receipts->count() > 1 || $receipt->receipt_group !== ReceiptGroups::GENERAL) {
            $snapshot[] = $receipts->map(fn ($row) => [
                (int) $row->id, $row->receipt_group, (int) $row->amount_minor, $row->receipt_number, $row->receipt_date,
            ])->all();
        }

        $priorPermitNumber = null;
        $pin = app(PermitRulePin::class)->find($applicationId);
        if ($isRenewal || isset($pin['renewal'])) {
            $renewal = $pin['renewal'] ?? [];
            $prior = app(PermitRenewals::class)->priorEvidence($application);
            if (! $prior || array_intersect_key($renewal, $prior) !== $prior) {
                throw ValidationException::withMessages(['authorization' => 'The prior permit does not match the signed renewal.']);
            }
            $priorPermitNumber = $prior['permit_number'];
            $snapshot[] = isset($prior['prior_import_id'])
                ? ['prior_import_id' => $prior['prior_import_id'], 'prior_permit_number' => $priorPermitNumber]
                : ['prior_issuance_id' => $prior['issuance_id'], 'prior_permit_number' => $priorPermitNumber];
        }

        if (($isRenewal || $project) && ($supplement = app(RenewalTreasuryAdjustments::class)
            ->releaseEvidence($applicationId, $payment, $collection, $receipts))) {
            $snapshot[] = $supplement['fingerprint'];
            if ($supplement['receipt']) {
                $receipts->push($supplement['receipt']);
            }
        }

        return [
            'receipt_id' => (int) $receipt->id, 'hash' => hash('sha256', json_encode($snapshot, JSON_THROW_ON_ERROR)),
            'receipts' => $receipts->all(), 'prior_permit_number' => $priorPermitNumber,
            'building_treasury_correction' => $project ? ($supplement['summary'] ?? null) : null,
        ];
    }
}
