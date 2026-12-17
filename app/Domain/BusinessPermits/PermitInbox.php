<?php

namespace App\Domain\BusinessPermits;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

class PermitInbox
{
    public function messages(int $customer): Builder
    {
        $payments = DB::table('business_permit_applications as applications')
            ->where('applications.customer_id', $customer)
            ->join('business_permit_assessments as assessments', 'assessments.application_id', '=', 'applications.id')
            ->join('business_permit_payment_requests as payments', 'payments.assessment_id', '=', 'assessments.id')
            ->where('assessments.status', 'approved')
            ->whereColumn('assessments.approved_hash', 'payments.assessment_hash');

        $assessment = (clone $payments)->whereIn('payments.status', ['ready', 'awaiting_payment', 'provider_confirmed'])
            ->selectRaw("'assessment' as kind, payments.id as reference, applications.business_name, payments.created_at as available_at");

        $receipt = (clone $payments)->where('payments.status', 'provider_confirmed')
            ->join('business_permit_collections as collections', 'collections.payment_id', '=', 'payments.id')
            ->leftJoin('permit_instant_checkouts as instant', 'instant.application_id', '=', 'applications.id')
            ->whereNotNull('collections.receipt_completed_at')
            ->where(fn (Builder $query) => $query->whereNull('instant.application_id')
                ->orWhere(fn (Builder $query) => $query->whereNotNull('instant.fulfilled_at')->whereNotNull('instant.receipt_pdf')))
            ->selectRaw("'receipt' as kind, applications.id as reference, applications.business_name, collections.receipt_completed_at as available_at");

        $permit = DB::table('business_permit_applications as applications')
            ->where('applications.customer_id', $customer)
            ->join('business_permit_authorizations as authorizations', 'authorizations.application_id', '=', 'applications.id')
            ->join('business_permit_issuances as issuances', 'issuances.authorization_id', '=', 'authorizations.id')
            ->whereNotNull('authorizations.released_at')
            ->selectRaw("'permit' as kind, applications.id as reference, applications.business_name, authorizations.released_at as available_at");

        return DB::query()->fromSub($assessment->unionAll($receipt)->unionAll($permit), 'messages')
            ->leftJoin('permit_inbox_reads as reads', function ($join) use ($customer) {
                $join->on('reads.kind', '=', 'messages.kind')
                    ->on('reads.reference', '=', 'messages.reference')
                    ->where('reads.customer_id', $customer);
            })->select('messages.*', 'reads.read_at');
    }
}
