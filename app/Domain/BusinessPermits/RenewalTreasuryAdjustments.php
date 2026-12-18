<?php

namespace App\Domain\BusinessPermits;

use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use SimpleSoftwareIO\QrCode\Generator;

final class RenewalTreasuryAdjustments
{
    public const RECEIPT_GROUP = 'renewal-supplement';

    public const BUILDING_RECEIPT_GROUP = 'building-supplement';

    public const EXCAVATION_RECEIPT_GROUP = 'excavation-supplement';

    public const DEMOLITION_RECEIPT_GROUP = 'demolition-supplement';

    public function __construct(private PaymentWorkflow $payments, private PermitRenewals $renewals) {}

    public function record(int $paymentId, string $sku, int $receiptsMinor, string $reason, int $actorId, string $actorName): int
    {
        return $this->recordAdjustment($paymentId, $reason, $actorId, $actorName, null,
            function (BusinessPermitApplication $application, array $pin, object $revision) use ($sku, $receiptsMinor, $reason) {
                $activities = $application->renewalActivities();
                if (! isset($pin['renewal'], $activities[$sku]) || $receiptsMinor < 0 || $receiptsMinor > 999_999_999_999 || blank($reason)) {
                    $this->reject('Choose an activity and enter the corrected gross receipts and reason.');
                }
                $rules = json_decode($revision->rules, true, flags: JSON_THROW_ON_ERROR);
                $input = $pin['renewal'];
                if (isset($input['activity_receipts_minor'])) {
                    $input['activity_receipts_minor'][$sku] = $receiptsMinor;
                } else {
                    $input['declared_receipts_minor'] = $receiptsMinor;
                }
                try {
                    [$revised, $lines] = $this->renewals->price($activities, $input, $rules);
                } catch (\DomainException|\InvalidArgumentException $exception) {
                    $this->reject($exception->getMessage());
                }

                return [
                    'corrected_sku' => $sku, 'gross_receipts_minor' => $receiptsMinor,
                    'original_declaration' => $pin['renewal']['declaration_fingerprint'],
                    'calculation' => $revised, 'lines' => $lines,
                ];
            });
    }

    public function recordProject(BuildingPermits $service, int $paymentId, int $correctedMinor, string $authority, string $reason, int $actorId, string $actorName): int
    {
        if ($correctedMinor <= 0 || $correctedMinor > 999_999_999_999 || blank($authority) || blank($reason)) {
            $this->reject('Enter a positive corrected permit fee, authority reference, and reason.');
        }

        return $this->recordAdjustment($paymentId, $reason, $actorId, $actorName, $service,
            function (BusinessPermitApplication $application, array $pin) use ($service, $correctedMinor, $authority) {
                abort_unless(isset($pin['building']), 404);

                return [
                    'service' => $service->serviceKey(), 'authority' => trim($authority),
                    'calculation' => ['total_minor' => $correctedMinor],
                    'lines' => [$service::NAME.' fee' => ['amount_minor' => $correctedMinor]],
                ];
            });
    }

    private function recordAdjustment(int $paymentId, string $reason, int $actorId, string $actorName, ?BuildingPermits $service, callable $calculate): int
    {
        $this->requireDevelopment();

        return DB::transaction(function () use ($paymentId, $reason, $actorId, $actorName, $service, $calculate) {
            $payment = DB::table('business_permit_payment_requests')->find($paymentId);
            abort_unless($payment, 404);
            $assessment = DB::table('business_permit_assessments')->find($payment->assessment_id);
            $application = BusinessPermitApplication::query()->lockForUpdate()->findOrFail($assessment->application_id);
            abort_unless($service ? $application->fee_sku === $service::SKU : $application->isRenewal(), 404);
            $this->payments->validateCurrent($payment);
            $collection = DB::table('business_permit_collections')->where('payment_id', $paymentId)->first();
            if (! $collection || $payment->status !== 'provider_confirmed' || ! $payment->provider_confirmed_at
                || (int) $payment->provider_target_minor !== (int) $payment->amount_minor
                || (int) $payment->provider_collected_minor !== (int) $payment->amount_minor
                || (int) $collection->amount_minor !== (int) $payment->amount_minor
                || $collection->currency !== $payment->currency || $collection->provider_reference !== $payment->external_reference
                || ! hash_equals($collection->assessment_hash, $payment->assessment_hash)) {
                $this->reject('A confirmed and receipted '.($service ? $service::NAME : 'renewal').' payment is required.');
            }
            $receipts = ReceiptGroups::complete($collection, $payment);
            if (DB::table('business_permit_authorizations')->where('application_id', $application->id)->exists()
                || DB::table('permit_renewal_treasury_adjustments')->where('application_id', $application->id)->exists()) {
                $this->reject('A Treasury correction must be opened before authorization and can be recorded only once.');
            }

            $pin = app(PermitRulePin::class)->find($application->id);
            abort_unless($pin, 404);
            $revision = DB::table('permit_rule_revisions')->find($pin['revision_id']);
            $correction = $calculate($application, $pin, $revision);
            $originalMinor = (int) $payment->amount_minor;
            $revisedMinor = $correction['calculation']['total_minor'];
            $delta = $revisedMinor - $originalMinor;
            if ($delta === 0 || $revisedMinor < 0 || $revisedMinor > 999_999_999_999) {
                $this->reject('The correction must produce a different, supported assessment total.');
            }
            $evidence = json_encode($correction + [
                'revision_fingerprint' => $revision->fingerprint, 'receipt_ids' => $receipts->pluck('id')->values()->all(),
            ], JSON_THROW_ON_ERROR);

            $id = DB::table('permit_renewal_treasury_adjustments')->insertGetId([
                'payment_id' => $paymentId, 'application_id' => $application->id, 'collection_id' => $collection->id,
                'revision_id' => $revision->id, 'assessment_hash' => $assessment->approved_hash,
                'evidence' => $evidence, 'evidence_hash' => hash('sha256', $evidence),
                'original_minor' => $originalMinor, 'revised_minor' => $revisedMinor, 'delta_minor' => $delta,
                'status' => $delta > 0 ? 'supplement_due' : 'treasury_review',
                'reason' => $reason, 'recorded_by' => $actorId, 'recorded_by_name' => $actorName,
                'created_at' => now(), 'updated_at' => now(),
            ]);
            if ($service) {
                app(StaffWorkflowExecution::class)->recordGuarded($application->id, 'treasury_correction_opened', $id);
            }

            return $id;
        });
    }

    public function generateQr(int $paymentId, int $actor): void
    {
        $this->requireDevelopment();
        $simulator = $this->simulator();
        DB::transaction(function () use ($paymentId, $actor, $simulator) {
            $adjustment = $this->lock($paymentId);
            if ($adjustment->status === 'supplement_qr_ready') {
                return;
            }
            if ($adjustment->status !== 'supplement_due') {
                $this->reject('This correction has no supplemental payment due.');
            }
            $reference = $simulator->renewalSupplementReference($adjustment);
            DB::table('permit_renewal_treasury_adjustments')->where('id', $adjustment->id)->update([
                'status' => 'supplement_qr_ready', 'simulation_reference' => $reference,
                'qr_requested_by' => $actor, 'updated_at' => now(),
            ]);
        });
    }

    public function reconcile(int $paymentId, int $actor): void
    {
        $this->requireDevelopment();
        $simulator = $this->simulator();
        DB::transaction(function () use ($paymentId, $actor, $simulator) {
            $adjustment = $this->lock($paymentId);
            if (in_array($adjustment->status, ['supplement_confirmed', 'reconciled'], true)) {
                return;
            }
            if ($adjustment->status !== 'supplement_qr_ready') {
                $this->reject('Generate the supplemental QR before checking payment.');
            }
            $confirmation = $simulator->checkRenewalSupplement($adjustment);
            if (! $confirmation['is_fully_collected'] || $confirmation['target_amount_minor'] !== (int) $adjustment->delta_minor
                || $confirmation['collected_total_minor'] !== (int) $adjustment->delta_minor) {
                $this->reject('The simulated provider did not confirm the exact supplemental amount.');
            }
            DB::table('permit_renewal_treasury_adjustments')->where('id', $adjustment->id)->update([
                'status' => 'supplement_confirmed', 'confirmed_minor' => $confirmation['collected_total_minor'],
                'confirmed_by' => $actor, 'confirmed_at' => now(), 'updated_at' => now(),
            ]);
        });
    }

    public function qr(?object $adjustment): ?string
    {
        if ($adjustment?->status !== 'supplement_qr_ready' || ! app()->environment('local', 'testing')
            || app(PilotActivation::class)->current()) {
            return null;
        }

        return base64_encode((string) (new Generator)->format('png')->size(240)->margin(4)
            ->generate('SIMULATED ONLY - NO PAYMENT: '.$adjustment->simulation_reference));
    }

    public function recordReceipt(int $paymentId, string $number, string $date, int $actorId, string $actorName): int
    {
        $this->requireDevelopment();
        $number = strtoupper(trim($number));
        Validator::make(['receipt_number' => $number, 'receipt_date' => $date], [
            'receipt_number' => ['required', 'string', 'max:100', 'regex:/\A[A-Z0-9][A-Z0-9\/-]*\z/'],
            'receipt_date' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
        ])->validate();

        try {
            return DB::transaction(function () use ($paymentId, $number, $date, $actorId, $actorName) {
                $applicationId = DB::table('permit_renewal_treasury_adjustments')->where('payment_id', $paymentId)->value('application_id');
                abort_unless($applicationId, 404);
                BusinessPermitApplication::query()->lockForUpdate()->findOrFail($applicationId);
                $adjustment = $this->lock($paymentId);
                $payment = DB::table('business_permit_payment_requests')->find($paymentId);
                $collection = DB::table('business_permit_collections')->find($adjustment->collection_id);
                $original = ReceiptGroups::complete($collection, $payment);
                $this->assertSupplementMatches($adjustment, $payment, $collection, $original);

                $existing = DB::table('business_permit_receipts')->where('renewal_adjustment_id', $adjustment->id)->first();
                if ($existing) {
                    if ($existing->receipt_number !== $number || $existing->receipt_date !== $date) {
                        $this->reject('A different supplemental receipt is already recorded.');
                    }
                    $this->releaseEvidence($applicationId, $payment, $collection, $original);

                    return $existing->id;
                }
                if ($adjustment->status !== 'supplement_confirmed') {
                    $this->reject('An exact confirmed supplemental payment is required before receipting.');
                }
                if (DB::table('permit_receipt_stock')->where('number', $number)->lockForUpdate()->first()) {
                    $this->reject('This number belongs to controlled receipt stock.');
                }
                $id = DB::table('business_permit_receipts')->insertGetId([
                    'collection_id' => $collection->id, 'renewal_adjustment_id' => $adjustment->id,
                    'receipt_number' => $number, 'receipt_date' => $date, 'receipt_group' => self::receiptGroup($adjustment),
                    'amount_minor' => $adjustment->delta_minor, 'recorded_by' => $actorId,
                    'recorded_by_name' => $actorName, 'recorded_at' => now(),
                ]);
                DB::table('permit_renewal_treasury_adjustments')->where('id', $adjustment->id)->update([
                    'status' => 'reconciled', 'updated_at' => now(),
                ]);
                $this->releaseEvidence($applicationId, $payment, $collection, $original);
                if (self::receiptGroup($adjustment) !== self::RECEIPT_GROUP) {
                    app(StaffWorkflowExecution::class)->recordGuarded($applicationId, 'treasury_correction_reconciled', $adjustment->id);
                }

                return $id;
            });
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['receipt_number' => 'That official receipt number or supplemental receipt is already recorded.']);
        }
    }

    public function resolveDecrease(int $paymentId, string $disposition, string $reference, int $amountMinor, int $actorId, string $actorName): int
    {
        $this->requireDevelopment();
        $reference = strtoupper(trim($reference));
        Validator::make(compact('disposition', 'reference', 'amountMinor'), [
            'disposition' => 'required|in:credit,refund',
            'reference' => ['required', 'string', 'max:100', 'regex:/\A[A-Z0-9][A-Z0-9\/-]*\z/'],
            'amountMinor' => 'required|integer|min:1|max:999999999999',
        ])->validate();

        try {
            return DB::transaction(function () use ($paymentId, $disposition, $reference, $amountMinor, $actorId, $actorName) {
                $applicationId = DB::table('permit_renewal_treasury_adjustments')->where('payment_id', $paymentId)->value('application_id');
                abort_unless($applicationId, 404);
                BusinessPermitApplication::query()->lockForUpdate()->findOrFail($applicationId);
                $adjustment = $this->lock($paymentId);
                $payment = DB::table('business_permit_payment_requests')->find($paymentId);
                $collection = DB::table('business_permit_collections')->find($adjustment->collection_id);
                $original = ReceiptGroups::complete($collection, $payment);
                $this->assertOriginalMatches($adjustment, $payment, $collection, $original);
                if ((int) $adjustment->delta_minor >= 0 || -(int) $adjustment->delta_minor !== $amountMinor) {
                    $this->reject('The Treasury decision must equal the confirmed overpayment.');
                }
                $existing = DB::table('permit_renewal_treasury_resolutions')->where('adjustment_id', $adjustment->id)->first();
                if ($existing) {
                    if ($existing->disposition !== $disposition || $existing->reference !== $reference || (int) $existing->amount_minor !== $amountMinor) {
                        $this->reject('A different Treasury decision is already recorded.');
                    }
                    $this->releaseEvidence($applicationId, $payment, $collection, $original);

                    return $existing->id;
                }
                if ($adjustment->status !== 'treasury_review') {
                    $this->reject('Only an overpayment in Treasury review can be resolved.');
                }
                $id = DB::table('permit_renewal_treasury_resolutions')->insertGetId([
                    'adjustment_id' => $adjustment->id, 'disposition' => $disposition, 'reference' => $reference,
                    'amount_minor' => $amountMinor, 'recorded_by' => $actorId, 'recorded_by_name' => $actorName,
                    'recorded_at' => now(),
                ]);
                DB::table('permit_renewal_treasury_adjustments')->where('id', $adjustment->id)->update([
                    'status' => 'reconciled', 'updated_at' => now(),
                ]);
                $this->releaseEvidence($applicationId, $payment, $collection, $original);
                if (self::receiptGroup($adjustment) !== self::RECEIPT_GROUP) {
                    app(StaffWorkflowExecution::class)->recordGuarded($applicationId, 'treasury_correction_reconciled', $adjustment->id);
                }

                return $id;
            });
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['reference' => 'That Treasury resolution reference is already recorded.']);
        }
    }

    public function holdsRelease(int $applicationId): bool
    {
        return DB::table('permit_renewal_treasury_adjustments')->where('application_id', $applicationId)
            ->where('status', '!=', 'reconciled')->exists();
    }

    public function releaseEvidence(int $applicationId, object $payment, object $collection, Collection $original): ?array
    {
        $adjustment = DB::table('permit_renewal_treasury_adjustments')->where('application_id', $applicationId)->first();
        if (! $adjustment) {
            return null;
        }
        if ($adjustment->status !== 'reconciled') {
            $this->reject(match (self::receiptGroup($adjustment)) {
                self::BUILDING_RECEIPT_GROUP => 'Permit release is on hold for a Building Permit Treasury correction.',
                self::EXCAVATION_RECEIPT_GROUP => 'Permit release is on hold for an Excavation Permit Treasury correction.',
                self::DEMOLITION_RECEIPT_GROUP => 'Permit release is on hold for a Demolition Permit Treasury correction.',
                default => 'Permit release is on hold for a Treasury renewal correction.',
            });
        }
        if ((int) $adjustment->delta_minor < 0) {
            $this->assertOriginalMatches($adjustment, $payment, $collection, $original);
            $resolution = DB::table('permit_renewal_treasury_resolutions')->where('adjustment_id', $adjustment->id)->first();
            if (! $resolution || ! in_array($resolution->disposition, ['credit', 'refund'], true) || blank($resolution->reference)
                || (int) $resolution->amount_minor !== -(int) $adjustment->delta_minor
                || (int) $original->sum('amount_minor') - (int) $resolution->amount_minor !== (int) $adjustment->revised_minor) {
                $this->reject('The Treasury overpayment decision does not reconcile to the revised assessment.');
            }

            return [
                'receipt' => null,
                'summary' => ['revised_minor' => (int) $adjustment->revised_minor, 'reference' => $resolution->reference, 'disposition' => $resolution->disposition],
                'fingerprint' => [
                    (int) $adjustment->id, $adjustment->evidence_hash, (int) $adjustment->revised_minor,
                    (int) $resolution->id, $resolution->disposition, $resolution->reference, (int) $resolution->amount_minor,
                    (int) $resolution->recorded_by, $resolution->recorded_at,
                ],
            ];
        }

        $this->assertSupplementMatches($adjustment, $payment, $collection, $original);
        $receipt = DB::table('business_permit_receipts')->where('renewal_adjustment_id', $adjustment->id)->first();
        if (! $receipt || (int) $receipt->collection_id !== (int) $collection->id
            || $receipt->receipt_group !== self::receiptGroup($adjustment) || (int) $receipt->amount_minor !== (int) $adjustment->confirmed_minor
            || (int) $original->sum('amount_minor') + (int) $receipt->amount_minor !== (int) $adjustment->revised_minor) {
            $this->reject('The supplemental receipt does not reconcile to the revised assessment.');
        }

        return [
            'receipt' => $receipt,
            'summary' => ['revised_minor' => (int) $adjustment->revised_minor, 'reference' => $receipt->receipt_number, 'disposition' => 'supplement'],
            'fingerprint' => [
                (int) $adjustment->id, $adjustment->evidence_hash, $adjustment->simulation_reference,
                (int) $adjustment->confirmed_minor, $adjustment->confirmed_at, (int) $adjustment->revised_minor,
                (int) $receipt->id, $receipt->receipt_number, $receipt->receipt_date, (int) $receipt->amount_minor,
            ],
        ];
    }

    public static function supplementReference(object $adjustment): string
    {
        $prefix = match (self::receiptGroup($adjustment)) {
            self::BUILDING_RECEIPT_GROUP => 'SIM-BUILDING-SUPPLEMENT-',
            self::EXCAVATION_RECEIPT_GROUP => 'SIM-EXCAVATION-SUPPLEMENT-',
            self::DEMOLITION_RECEIPT_GROUP => 'SIM-DEMOLITION-SUPPLEMENT-',
            default => 'SIM-RENEWAL-SUPPLEMENT-',
        };

        return $prefix.$adjustment->id;
    }

    private static function receiptGroup(object $adjustment): string
    {
        return match (json_decode($adjustment->evidence, true, flags: JSON_THROW_ON_ERROR)['service'] ?? null) {
            'building' => self::BUILDING_RECEIPT_GROUP,
            'excavation' => self::EXCAVATION_RECEIPT_GROUP,
            'demolition' => self::DEMOLITION_RECEIPT_GROUP,
            default => self::RECEIPT_GROUP,
        };
    }

    private function assertSupplementMatches(object $adjustment, object $payment, object $collection, Collection $original): void
    {
        $this->assertOriginalMatches($adjustment, $payment, $collection, $original);
        if ((int) $adjustment->delta_minor <= 0 || (int) $adjustment->confirmed_minor !== (int) $adjustment->delta_minor
            || ! $adjustment->confirmed_at || $adjustment->simulation_reference !== self::supplementReference($adjustment)) {
            $this->reject('The supplemental collection does not reconcile to the revised assessment.');
        }
    }

    private function assertOriginalMatches(object $adjustment, object $payment, object $collection, Collection $original): void
    {
        $evidence = json_decode($adjustment->evidence, true, flags: JSON_THROW_ON_ERROR);
        if (! hash_equals($adjustment->evidence_hash, hash('sha256', $adjustment->evidence))
            || (int) $adjustment->payment_id !== (int) $payment->id || $payment->status !== 'provider_confirmed'
            || (int) $adjustment->collection_id !== (int) $collection->id || (int) $collection->payment_id !== (int) $payment->id
            || ! hash_equals($adjustment->assessment_hash, $payment->assessment_hash)
            || ! hash_equals($collection->assessment_hash, $payment->assessment_hash)
            || $collection->currency !== $payment->currency || $collection->provider_reference !== $payment->external_reference
            || (int) $payment->provider_target_minor !== (int) $payment->amount_minor
            || (int) $payment->provider_collected_minor !== (int) $payment->amount_minor
            || (int) $collection->amount_minor !== (int) $payment->amount_minor
            || $original->pluck('id')->values()->all() !== ($evidence['receipt_ids'] ?? [])
            || (int) $adjustment->original_minor !== (int) $payment->amount_minor
            || (int) $adjustment->revised_minor !== ($evidence['calculation']['total_minor'] ?? null)
            || (int) $adjustment->original_minor + (int) $adjustment->delta_minor !== (int) $adjustment->revised_minor) {
            $this->reject('The original collection and Treasury correction do not reconcile.');
        }
    }

    private function lock(int $paymentId): object
    {
        $adjustment = DB::table('permit_renewal_treasury_adjustments')->where('payment_id', $paymentId)->lockForUpdate()->first();
        abort_unless($adjustment, 404);
        $this->payments->validateCurrent(DB::table('business_permit_payment_requests')->find($paymentId));
        if (! hash_equals($adjustment->evidence_hash, hash('sha256', $adjustment->evidence))
            || (int) $adjustment->revised_minor - (int) $adjustment->original_minor !== (int) $adjustment->delta_minor) {
            $this->reject('The correction evidence has changed.');
        }

        return $adjustment;
    }

    private function simulator(): LocalPermitSimulation
    {
        $client = app(XChangePartnerClient::class);
        if (! $client instanceof LocalPermitSimulation || ! $client->enabled()) {
            $this->reject('Supplemental QR Ph is available only with the local simulator.');
        }

        return $client;
    }

    private function requireDevelopment(): void
    {
        abort_unless(app()->environment('local', 'testing'), 404);
        abort_if(app(PilotActivation::class)->current(), 409);
    }

    private function reject(string $message): never
    {
        throw ValidationException::withMessages(['treasury_correction' => $message]);
    }
}
