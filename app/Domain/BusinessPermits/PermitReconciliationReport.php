<?php

namespace App\Domain\BusinessPermits;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Webkul\Sales\Models\OrderItem;

final class PermitReconciliationReport
{
    public function paginate(bool $exceptionsOnly = false): LengthAwarePaginator
    {
        $paidInvoice = DB::table('order_items')
            ->join('invoices', 'invoices.order_id', '=', 'order_items.order_id')
            ->whereRaw(db_grammar()->jsonExtractText('order_items.additional', '$.permit_assessment_id')
                .' = '.db_grammar()->castToString('assessments.id'))
            ->whereColumn('order_items.additional->permit_assessment_hash', 'assessments.approved_hash')
            ->whereColumn('invoices.grand_total', 'assessments.submitted_total')->where('invoices.state', 'paid');
        $expectedInvoice = fn ($query) => $query->whereJsonContainsKey('pins.effective_rules->building')
            ->orWhereJsonContainsKey('pins.effective_rules->renewal_lines')
            ->orWhereJsonContainsKey('pins.effective_rules->fixed_business_lines');
        $invoiceRequirement = DB::query()->selectRaw('1')->where($expectedInvoice);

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
            ->when($exceptionsOnly, fn ($query) => $query->where(fn ($exceptions) => $exceptions
                ->where('payments.status', 'review_required')
                ->orWhere(fn ($missing) => $missing->where('payments.status', 'provider_confirmed')
                    ->where($expectedInvoice)->whereNotExists($paidInvoice))
                ->orWhere(fn ($coverage) => $coverage->whereNotNull('collections.id')->whereNull('collections.receipt_completed_at'))))
            ->select([
                'applications.id', 'applications.business_name', 'applications.fee_sku', 'applications.status',
                'applications.renews_issuance_id', 'applications.renews_prior_import_id',
                'pins.revision_id as fee_revision', 'pins.effective_hash as pin_hash',
                'assessments.id as assessment_id', 'assessments.status as assessment_status',
                'assessments.submitted_total', 'assessments.approved_hash',
                'payments.id as payment_id', 'payments.status as payment_status', 'payments.amount_minor',
                'payments.attempt_reference', 'payments.provider_collected_minor', 'payments.provider_target_minor',
                'payments.provider_confirmed_at', 'collections.id as collection_id', 'collections.receipt_completed_at',
                'adjustments.status as adjustment_status', 'adjustments.revised_minor',
                'authorizations.id as authorization_id', 'authorizations.released_at',
                'issuances.permit_number', 'issuances.id as issuance_id',
            ])->selectRaw('exists ('.$paidInvoice->toSql().') as paid_invoice', $paidInvoice->getBindings())
            ->selectRaw('exists ('.$invoiceRequirement->toSql().') as expects_invoice', $invoiceRequirement->getBindings())
            ->orderByDesc('applications.id')->paginate(20);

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
            $row->exceptions = array_filter([
                $row->payment_status === 'review_required' ? 'Payment evidence mismatch' : null,
                $row->payment_status === 'provider_confirmed' && $row->expects_invoice && ! $row->paid_invoice ? 'Paid invoice missing or invalid' : null,
                $row->collection_id && ! $row->receipt_completed_at ? 'Incomplete receipt groups' : null,
            ]);

            return $row;
        });
    }
}
