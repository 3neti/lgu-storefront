<?php

namespace App\Domain\BusinessPermits;

use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class TreasuryWorkflow
{
    public function __construct(private PaymentWorkflow $payments) {}

    public function recordCollection(int $paymentId, int $staffId, string $staffName): int
    {
        return DB::transaction(function () use ($paymentId, $staffId, $staffName) {
            $payment = DB::table('business_permit_payment_requests')->where('id', $paymentId)->lockForUpdate()->first();
            abort_unless($payment, 404);
            $this->payments->validateCurrent($payment);
            if ($payment->status !== 'provider_confirmed' || ! $payment->provider_confirmed_at || ! $payment->provider_checked_at || ! $payment->attempt_reference
                || $payment->currency !== 'PHP' || (int) $payment->amount_minor <= 0 || $payment->provider_target_minor === null || $payment->provider_collected_minor === null
                || (int) $payment->provider_target_minor !== (int) $payment->amount_minor || (int) $payment->provider_collected_minor !== (int) $payment->amount_minor) {
                throw ValidationException::withMessages(['collection' => 'A matching, fully provider-confirmed payment is required.']);
            }
            $existing = DB::table('business_permit_collections')->where('payment_id', $paymentId)->first();
            if ($existing) {
                if ((int) $existing->amount_minor !== (int) $payment->amount_minor || $existing->currency !== $payment->currency || ! hash_equals($existing->assessment_hash, $payment->assessment_hash) || $existing->provider_reference !== $payment->external_reference) {
                    throw ValidationException::withMessages(['collection' => 'The recorded collection no longer matches the payment.']);
                }

                ReceiptGroups::verifyAllocation($existing, $payment);

                return $existing->id;
            }

            app(PermitOrderWorkflow::class)->requirePaidInvoice($payment);
            $allocations = ReceiptGroups::allocate($payment);
            $id = DB::table('business_permit_collections')->insertGetId([
                'receipt_allocations' => json_encode($allocations, JSON_THROW_ON_ERROR),
                'payment_id' => $paymentId, 'amount_minor' => $payment->amount_minor, 'currency' => $payment->currency,
                'assessment_hash' => $payment->assessment_hash, 'provider_reference' => $payment->external_reference,
                'recorded_by' => $staffId, 'recorded_by_name' => $staffName, 'recorded_at' => now(),
            ]);
            $applicationId = DB::table('business_permit_assessments')->where('id', $payment->assessment_id)->value('application_id');
            app(StaffWorkflowExecution::class)->record((int) $applicationId, 'record_collection', 'recorded', $id);

            return $id;
        });
    }

    public function recordReceipt(int $paymentId, string $number, string $date, int $staffId, string $staffName, ?int $stockId = null, string $group = ReceiptGroups::GENERAL): int
    {
        $number = strtoupper(trim($number));
        Validator::make(['receipt_number' => $number, 'receipt_date' => $date], [
            'receipt_number' => ['required', 'string', 'max:100', 'regex:/\A[A-Z0-9][A-Z0-9\/-]*\z/'],
            'receipt_date' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
        ])->validate();

        try {
            return DB::transaction(function () use ($paymentId, $number, $date, $staffId, $staffName, $stockId, $group) {
                $payment = DB::table('business_permit_payment_requests')->where('id', $paymentId)->lockForUpdate()->first();
                abort_unless($payment, 404);
                $this->payments->validateCurrent($payment);
                $collection = DB::table('business_permit_collections')->where('payment_id', $paymentId)->first();
                if (! $collection || $payment->status !== 'provider_confirmed' || (int) $collection->amount_minor !== (int) $payment->amount_minor || $collection->currency !== $payment->currency || ! hash_equals($collection->assessment_hash, $payment->assessment_hash) || $collection->provider_reference !== $payment->external_reference || (int) $payment->provider_target_minor !== (int) $payment->amount_minor || (int) $payment->provider_collected_minor !== (int) $payment->amount_minor) {
                    throw ValidationException::withMessages(['receipt' => 'A matching treasury collection is required.']);
                }
                $allocations = ReceiptGroups::verifyAllocation($collection, $payment);
                if (! array_key_exists($group, $allocations) || ($stockId !== null && array_keys($allocations) !== [ReceiptGroups::GENERAL])) {
                    throw ValidationException::withMessages(['receipt_group' => 'Select an approved receipt group for this collection.']);
                }
                $existing = DB::table('business_permit_receipts')->where('collection_id', $collection->id)
                    ->where('receipt_group', $group)->first();
                if ($existing) {
                    if ($existing->receipt_number !== $number || $existing->receipt_date !== $date) {
                        throw ValidationException::withMessages(['receipt' => 'A different official receipt is already recorded for this group.']);
                    }

                    return $existing->id;
                }
                $stock = DB::table('permit_receipt_stock')->where('number', $number)->lockForUpdate()->first();
                if (($stock && ((int) $stock->id !== $stockId || $stock->receipt_id)) || (! $stock && $stockId !== null)) {
                    throw ValidationException::withMessages(['receipt_number' => 'This number belongs to controlled receipt stock.']);
                }

                if (DB::table('business_permit_receipts')->where('receipt_number', $number)->exists()) {
                    throw ValidationException::withMessages(['receipt_number' => 'This official receipt number is already recorded.']);
                }

                $id = DB::table('business_permit_receipts')->insertGetId([
                    'collection_id' => $collection->id, 'receipt_group' => $group, 'amount_minor' => $allocations[$group], 'receipt_number' => $number, 'receipt_date' => $date,
                    'recorded_by' => $staffId, 'recorded_by_name' => $staffName, 'recorded_at' => now(),
                ]);
                if (ReceiptGroups::covers($collection, $allocations, ReceiptGroups::receipts($collection))) {
                    DB::table('business_permit_collections')->where('id', $collection->id)->update(['receipt_completed_at' => now()]);
                    $applicationId = DB::table('business_permit_assessments')->where('id', $payment->assessment_id)->value('application_id');
                    app(StaffWorkflowExecution::class)->record((int) $applicationId, 'record_official_receipt', 'recorded', $id);
                }

                return $id;
            });
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['receipt_number' => 'This official receipt number is already recorded.']);
        }
    }
}
