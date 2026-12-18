<?php

namespace App\Domain\BusinessPermits;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Webkul\Sales\Models\OrderItem;

final class PermitReconciliationReport
{
    public function paginate(): LengthAwarePaginator
    {
        $rows = DB::table('business_permit_applications as applications')
            ->leftJoin('permit_application_rule_pins as pins', 'pins.application_id', '=', 'applications.id')
            ->leftJoin('business_permit_assessments as assessments', fn ($join) => $join
                ->on('assessments.application_id', '=', 'applications.id')->where('assessments.status', '!=', 'superseded'))
            ->leftJoin('business_permit_payment_requests as payments', 'payments.assessment_id', '=', 'assessments.id')
            ->leftJoin('business_permit_collections as collections', 'collections.payment_id', '=', 'payments.id')
            ->leftJoin('permit_renewal_treasury_adjustments as adjustments', 'adjustments.payment_id', '=', 'payments.id')
            ->leftJoin('business_permit_authorizations as authorizations', 'authorizations.application_id', '=', 'applications.id')
            ->leftJoin('business_permit_issuances as issuances', 'issuances.authorization_id', '=', 'authorizations.id')
            ->where('applications.status', '!=', ApplicationStatus::Draft->value)
            ->select([
                'applications.id', 'applications.business_name', 'applications.fee_sku', 'applications.status',
                'applications.renews_issuance_id', 'applications.renews_prior_import_id',
                'pins.revision_id as fee_revision', 'pins.effective_hash as pin_hash',
                'assessments.id as assessment_id', 'assessments.status as assessment_status',
                'assessments.submitted_total', 'assessments.approved_hash',
                'payments.id as payment_id', 'payments.status as payment_status', 'payments.amount_minor',
                'payments.attempt_reference', 'payments.provider_collected_minor',
                'payments.provider_confirmed_at', 'collections.id as collection_id', 'collections.receipt_completed_at',
                'adjustments.status as adjustment_status', 'adjustments.revised_minor',
                'authorizations.id as authorization_id', 'authorizations.released_at',
                'issuances.permit_number', 'issuances.id as issuance_id',
            ])->orderByDesc('applications.id')->paginate(20);

        $assessmentIds = $rows->getCollection()->whereNotNull('approved_hash')->pluck('assessment_id');
        $items = OrderItem::with('order.invoices')->whereIn('additional->permit_assessment_id', $assessmentIds)
            ->get()->groupBy(fn (OrderItem $item) => $item->additional['permit_assessment_id']);
        $receipts = DB::table('business_permit_receipts')
            ->whereIn('collection_id', $rows->getCollection()->pluck('collection_id')->filter())
            ->orderBy('id')->get(['collection_id', 'receipt_number', 'receipt_group', 'amount_minor'])->groupBy('collection_id');

        return $rows->through(function (object $row) use ($items, $receipts): object {
            $project = BuildingPermits::forSku($row->fee_sku);
            $row->service = match (true) {
                $row->renews_issuance_id !== null || $row->renews_prior_import_id !== null => 'Business Permit Renewal',
                $project !== null => $project::NAME,
                default => 'New Business Permit',
            };
            $row->orders = $items->get($row->assessment_id, collect())
                ->filter(fn (OrderItem $item) => ($item->additional['permit_assessment_hash'] ?? null) === $row->approved_hash)
                ->pluck('order')->filter()->unique('id');
            $row->receipts = $receipts->get($row->collection_id, collect());

            return $row;
        });
    }
}
