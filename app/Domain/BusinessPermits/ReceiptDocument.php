<?php

namespace App\Domain\BusinessPermits;

use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

class ReceiptDocument
{
    public function __construct(private InstantCheckout $instant, private PaymentWorkflow $payments) {}

    public function available(int $applicationId): bool
    {
        $checkout = DB::table('permit_instant_checkouts')->where('application_id', $applicationId)->first(['fulfilled_at', 'receipt_pdf']);

        return $checkout
            ? $checkout->fulfilled_at !== null && $checkout->receipt_pdf !== null
            : $this->recorded($applicationId)->exists();
    }

    public function render(int $applicationId): string
    {
        if (DB::table('permit_instant_checkouts')->where('application_id', $applicationId)->exists()) {
            return $this->instant->receipt($applicationId);
        }

        $receipt = $this->recorded($applicationId)->first([
            'collections.id', 'collections.receipt_allocations', 'collections.receipt_completed_at', 'payments.id as payment_id',
            'collections.amount_minor', 'collections.currency', 'collections.assessment_hash',
            'collections.provider_reference', 'assessments.snapshot_data',
        ]);
        abort_unless($receipt, 404);

        $payment = DB::table('business_permit_payment_requests')->find($receipt->payment_id);
        $this->payments->validateCurrent($payment);
        abort_unless(
            (int) $receipt->amount_minor === (int) $payment->amount_minor
            && (int) $payment->provider_target_minor === (int) $payment->amount_minor
            && (int) $payment->provider_collected_minor === (int) $payment->amount_minor
            && $receipt->currency === $payment->currency
            && hash_equals($receipt->assessment_hash, $payment->assessment_hash)
            && $receipt->provider_reference === $payment->external_reference,
            409
        );

        $assessment = json_decode($receipt->snapshot_data, true, flags: JSON_THROW_ON_ERROR);
        $entries = ReceiptGroups::complete($receipt, $payment);

        return Pdf::loadView('business-permits.recorded-receipt', ['collection' => $receipt, 'assessment' => $assessment, 'entries' => $entries])
            ->setPaper('a4')->setOption(['isRemoteEnabled' => false, 'isPhpEnabled' => false])->output();
    }

    private function recorded(int $applicationId): Builder
    {
        return DB::table('business_permit_receipts as receipts')
            ->join('business_permit_collections as collections', 'collections.id', '=', 'receipts.collection_id')
            ->join('business_permit_payment_requests as payments', 'payments.id', '=', 'collections.payment_id')
            ->join('business_permit_assessments as assessments', 'assessments.id', '=', 'payments.assessment_id')
            ->where('assessments.application_id', $applicationId)->where('payments.status', 'provider_confirmed')
            ->whereNotNull('collections.receipt_completed_at');
    }
}
