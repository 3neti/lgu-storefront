<?php

namespace App\Http\Controllers\Domain\BusinessPermits;

use App\Domain\BusinessPermits\LocalPermitSimulation;
use App\Domain\BusinessPermits\PaymentWorkflow;
use App\Domain\BusinessPermits\PermitOrderWorkflow;
use App\Domain\BusinessPermits\ReceiptDocument;
use App\Domain\BusinessPermits\XChangePartnerClient;
use App\Http\Controllers\Controller;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

class PaymentController extends Controller
{
    public function prepare(int $assessment, PaymentWorkflow $workflow): RedirectResponse
    {
        $workflow->prepare($assessment, auth()->guard('admin')->id());

        return redirect()->route('admin.permit-assessments.show', $assessment)->with('status', 'Payment request prepared for the approved assessment.');
    }

    public function reconcile(int $payment, PaymentWorkflow $workflow): RedirectResponse
    {
        try {
            $workflow->reconcileForStaff($payment, auth()->guard('admin')->id(), allowRecovery: bouncer()->hasPermission('permit-treasury'));
        } catch (HttpExceptionInterface $exception) {
            throw $exception;
        } catch (ConnectionException|RequestException|RuntimeException $exception) {
            return back()->withErrors(['payment' => 'Payment status could not be checked. Do not ask the applicant to pay again while confirmation is pending.']);
        }

        return back()->with('status', 'Payment status checked with the provider.');
    }

    public function show(int $payment, PaymentWorkflow $workflow, XChangePartnerClient $client, ReceiptDocument $receipts): View
    {
        $record = $workflow->ownedPayment($payment, auth()->guard('customer')->id());
        $workflow->validateCurrent($record);
        $assessment = DB::table('business_permit_assessments')->find($record->assessment_id);
        $assessmentDetails = json_decode($assessment->snapshot_data, true, flags: JSON_THROW_ON_ERROR);
        $qr = $record->status === 'awaiting_payment' && $record->qr_image && $record->qr_expires_at && now()->lt(Carbon::parse($record->qr_expires_at, 'UTC'))
            ? Crypt::decryptString($record->qr_image) : null;

        $collection = DB::table('business_permit_collections')->where('payment_id', $payment)->first();
        $recordedReceipts = $collection?->receipt_completed_at ? DB::table('business_permit_receipts')->where('collection_id', $collection->id)->orderBy('id')->get() : collect();

        $instantFulfilled = DB::table('permit_instant_checkouts')->where('payment_id', $payment)->whereNotNull('fulfilled_at')->exists();

        $order = app(PermitOrderWorkflow::class)->existing($assessment->id, $assessment->approved_hash);

        return view('business-permits.payment', ['payment' => $record, 'qr' => $qr, 'enabled' => isset($assessmentDetails['building']) ? $client instanceof LocalPermitSimulation && $client->buildingCheckoutEnabled($assessment) : $client->enabled(), 'simulated' => $client instanceof LocalPermitSimulation || isset($assessmentDetails['renewal']) || isset($assessmentDetails['building']), 'collection' => $collection, 'recordedReceipts' => $recordedReceipts, 'receiptAvailable' => $receipts->available($assessment->application_id), 'instantFulfilled' => $instantFulfilled, 'assessmentDetails' => $assessmentDetails, 'order' => $order]);
    }

    public function initiate(int $payment, PaymentWorkflow $workflow): RedirectResponse
    {
        $workflow->ownedPayment($payment, auth()->guard('customer')->id());
        try {
            $workflow->initiate($payment, auth()->guard('customer')->id());
        } catch (ConnectionException|RequestException|RuntimeException $exception) {
            return back()->withErrors(['payment' => 'Payment instructions are unavailable. The same request can be retried; do not pay twice.']);
        }

        return redirect()->route('business-permits.payment.show', $payment)->with('status', 'Payment instructions are ready.');
    }

    public function check(int $payment, PaymentWorkflow $workflow): RedirectResponse
    {
        $workflow->ownedPayment($payment, auth()->guard('customer')->id());
        try {
            $workflow->check($payment, auth()->guard('customer')->id());
        } catch (ConnectionException|RequestException|RuntimeException $exception) {
            return back()->withErrors(['payment' => 'Payment status could not be checked. Do not pay again while confirmation is pending.']);
        }

        return redirect()->route('business-permits.payment.show', $payment)->with('status', 'Payment status checked.');
    }
}
