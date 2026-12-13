<?php

namespace App\Http\Controllers\Domain\BusinessPermits;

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
            ->leftJoin('business_permit_receipts as receipts', 'receipts.collection_id', '=', 'collections.id')
            ->where('payments.status', 'provider_confirmed')
            ->select('payments.id', 'payments.amount_minor', 'payments.provider_confirmed_at', 'applications.business_name', 'applications.fee_name', 'collections.recorded_at as collection_recorded_at', 'receipts.receipt_number')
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
        $receipt = $collection ? DB::table('business_permit_receipts')->where('collection_id', $collection->id)->first() : null;

        return view('business-permits.treasury-show', compact('record', 'collection', 'receipt'));
    }

    public function collect(int $payment, TreasuryWorkflow $workflow): RedirectResponse
    {
        $actor = auth()->guard('admin')->user();
        $workflow->recordCollection($payment, $actor->id, $actor->name);

        return redirect()->route('admin.permit-treasury.show', $payment)->with('status', 'Treasury collection recorded.');
    }

    public function receipt(Request $request, int $payment, TreasuryWorkflow $workflow): RedirectResponse
    {
        $data = $request->validate(['receipt_number' => ['required', 'string', 'max:100'], 'receipt_date' => ['required', 'string']]);
        $actor = auth()->guard('admin')->user();
        $workflow->recordReceipt($payment, $data['receipt_number'], $data['receipt_date'], $actor->id, $actor->name);

        return redirect()->route('admin.permit-treasury.show', $payment)->with('status', 'Official receipt details recorded.');
    }
}
