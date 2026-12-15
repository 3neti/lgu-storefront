<?php

namespace App\Http\Controllers\Domain\BusinessPermits;

use App\Domain\BusinessPermits\ReceiptGroups;
use App\Domain\BusinessPermits\TreasuryWorkflow;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class TreasuryController extends Controller
{
    public function index(): View
    {
        $payments = DB::table('business_permit_payment_requests as payments')
            ->join('business_permit_assessments as assessments', 'assessments.id', '=', 'payments.assessment_id')
            ->join('business_permit_applications as applications', 'applications.id', '=', 'assessments.application_id')
            ->leftJoin('business_permit_collections as collections', 'collections.payment_id', '=', 'payments.id')
            ->where('payments.status', 'provider_confirmed')
            ->select('payments.id', 'payments.amount_minor', 'payments.provider_confirmed_at', 'applications.business_name', 'applications.fee_name', 'collections.recorded_at as collection_recorded_at', 'collections.receipt_completed_at')
            ->orderByDesc('payments.id')->paginate(20);

        return view('business-permits.treasury-index', compact('payments'));
    }

    public function show(int $payment): View
    {
        $record = DB::table('business_permit_payment_requests as payments')
            ->join('business_permit_assessments as assessments', 'assessments.id', '=', 'payments.assessment_id')
            ->join('business_permit_applications as applications', 'applications.id', '=', 'assessments.application_id')
            ->where('payments.id', $payment)->where('payments.status', 'provider_confirmed')
            ->select('payments.*', 'applications.business_name', 'applications.owner_name', 'applications.fee_name')->first();
        abort_unless($record, 404);
        $collection = DB::table('business_permit_collections')->where('payment_id', $payment)->first();
        $receipts = $collection ? ReceiptGroups::receipts($collection) : collect();
        $allocations = $collection ? ReceiptGroups::forCollection($collection) : [];

        return view('business-permits.treasury-show', compact('record', 'collection', 'receipts', 'allocations'));
    }

    public function collect(int $payment, TreasuryWorkflow $workflow): RedirectResponse
    {
        $actor = auth()->guard('admin')->user();
        $workflow->recordCollection($payment, $actor->id, $actor->name);

        return redirect()->route('admin.permit-treasury.show', $payment)->with('status', 'Treasury collection recorded.');
    }

    public function receipt(Request $request, int $payment, TreasuryWorkflow $workflow): RedirectResponse
    {
        $data = $request->validate(['receipt_number' => ['required', 'string', 'max:100'], 'receipt_date' => ['required', 'string'], 'receipt_group' => ['nullable', 'string', 'max:48', ReceiptGroups::RULE]]);
        $actor = auth()->guard('admin')->user();
        $workflow->recordReceipt($payment, $data['receipt_number'], $data['receipt_date'], $actor->id, $actor->name, group: $data['receipt_group'] ?? ReceiptGroups::GENERAL);

        return redirect()->route('admin.permit-treasury.show', $payment)->with('status', 'Official receipt details recorded.');
    }
}
