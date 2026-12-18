<?php

namespace App\Http\Controllers\Domain\BusinessPermits;

use App\Domain\BusinessPermits\BuildingPermits;
use App\Domain\BusinessPermits\BusinessPermitApplication;
use App\Domain\BusinessPermits\PaymentWorkflow;
use App\Domain\BusinessPermits\PermitOrderWorkflow;
use App\Domain\BusinessPermits\PermitReconciliationReport;
use App\Domain\BusinessPermits\PilotActivation;
use App\Domain\BusinessPermits\ReceiptGroups;
use App\Domain\BusinessPermits\RenewalTreasuryAdjustments;
use App\Domain\BusinessPermits\TreasuryWorkflow;
use App\Http\Controllers\Controller;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

class TreasuryController extends Controller
{
    public function index(): View
    {
        $payments = DB::table('business_permit_payment_requests as payments')
            ->join('business_permit_assessments as assessments', 'assessments.id', '=', 'payments.assessment_id')
            ->join('business_permit_applications as applications', 'applications.id', '=', 'assessments.application_id')
            ->leftJoin('business_permit_collections as collections', 'collections.payment_id', '=', 'payments.id')
            ->leftJoin('permit_renewal_treasury_adjustments as adjustments', 'adjustments.payment_id', '=', 'payments.id')
            ->where(fn ($query) => $query->where('payments.status', 'provider_confirmed')
                ->orWhere(fn ($issued) => $issued->where(fn ($source) => $source->whereNotNull('applications.renews_issuance_id')->orWhereNotNull('applications.renews_prior_import_id')->orWhereIn('applications.fee_sku', array_map(fn ($service) => $service::SKU, BuildingPermits::services())))
                    ->whereNotNull('payments.attempt_reference')
                    ->whereIn('payments.status', ['awaiting_payment', 'review_required', 'closed_unpaid'])))
            ->select('payments.id', 'payments.amount_minor', 'payments.status as payment_status', 'payments.provider_confirmed_at', 'applications.business_name', 'applications.fee_name', 'collections.recorded_at as collection_recorded_at', 'collections.receipt_completed_at', 'adjustments.status as adjustment_status', 'adjustments.delta_minor as adjustment_delta_minor')
            ->orderByRaw("CASE WHEN adjustments.status = 'treasury_review' THEN 0 WHEN adjustments.id IS NOT NULL THEN 1 ELSE 2 END")
            ->orderByDesc('payments.id')->paginate(20);

        return view('business-permits.treasury-index', compact('payments'));
    }

    public function reconciliation(PermitReconciliationReport $report): View
    {
        return view('business-permits.reconciliation', ['applications' => $report->paginate(), 'exceptionsOnly' => false]);
    }

    public function exceptions(PermitReconciliationReport $report): View
    {
        return view('business-permits.reconciliation', ['applications' => $report->paginate(exceptionsOnly: true), 'exceptionsOnly' => true]);
    }

    public function show(int $payment, RenewalTreasuryAdjustments $adjustments): View
    {
        $record = DB::table('business_permit_payment_requests as payments')
            ->join('business_permit_assessments as assessments', 'assessments.id', '=', 'payments.assessment_id')
            ->join('business_permit_applications as applications', 'applications.id', '=', 'assessments.application_id')
            ->where('payments.id', $payment)->where(fn ($query) => $query->whereIn('payments.status', ['provider_confirmed', 'review_required'])
            ->orWhere(fn ($issued) => $issued->where(fn ($source) => $source->whereNotNull('applications.renews_issuance_id')->orWhereNotNull('applications.renews_prior_import_id')->orWhereIn('applications.fee_sku', array_map(fn ($service) => $service::SKU, BuildingPermits::services())))
                ->whereNotNull('payments.attempt_reference')
                ->whereIn('payments.status', ['awaiting_payment', 'review_required', 'closed_unpaid'])))
            ->select('payments.*', 'applications.id as application_id', 'applications.renews_issuance_id', 'applications.renews_prior_import_id', 'applications.fee_sku', 'applications.business_name', 'applications.owner_name', 'applications.fee_name')->first();
        abort_unless($record, 404);
        $collection = DB::table('business_permit_collections')->where('payment_id', $payment)->first();
        $receipts = $collection ? ReceiptGroups::receipts($collection) : collect();
        $allocations = $collection ? ReceiptGroups::forCollection($collection) : [];

        $isRenewal = $record->renews_issuance_id || $record->renews_prior_import_id;
        $project = BuildingPermits::forSku($record->fee_sku);
        $adjustment = ($isRenewal || $project)
            ? DB::table('permit_renewal_treasury_adjustments')->where('payment_id', $payment)->first()
            : null;
        $canAdjust = ($isRenewal || $project) && $collection?->receipt_completed_at
            && app()->environment('local', 'testing') && ! app(PilotActivation::class)->current()
            && ! DB::table('business_permit_authorizations')->where('application_id', $record->application_id)->exists();
        $activities = $isRenewal && $canAdjust
            ? BusinessPermitApplication::findOrFail($record->application_id)->renewalActivities()
            : [];
        $supplementalQr = $adjustments->qr($adjustment);
        $supplementalReceipt = $adjustment?->status === 'reconciled'
            ? DB::table('business_permit_receipts')->where('renewal_adjustment_id', $adjustment->id)->first()
            : null;

        $resolution = $adjustment?->status === 'reconciled' && (int) $adjustment->delta_minor < 0
            ? DB::table('permit_renewal_treasury_resolutions')->where('adjustment_id', $adjustment->id)->first()
            : null;

        $missingInvoice = $record->status === 'provider_confirmed' && ! app(PermitOrderWorkflow::class)->hasRequiredInvoice($record);
        $paymentHistory = DB::table('business_permit_payment_events as events')
            ->leftJoin('admins', fn ($join) => $join->on('admins.id', '=', 'events.actor_id')->where('events.actor_type', 'admin'))
            ->where('events.payment_id', $payment)->whereIn('events.action', ['review_required', 'provider_confirmed', 'invoice_recovered'])
            ->orderBy('events.id')->get(['events.action', 'events.actor_type', 'events.actor_id', 'events.created_at', 'admins.name']);

        return view('business-permits.treasury-show', compact('record', 'collection', 'receipts', 'allocations', 'canAdjust', 'adjustment', 'activities', 'supplementalQr', 'supplementalReceipt', 'resolution', 'paymentHistory', 'missingInvoice', 'isRenewal'));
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

    public function reconcileRenewalCorrection(int $payment, PaymentWorkflow $workflow): RedirectResponse
    {
        return $this->reconcileCorrection($payment, $workflow, service: null);
    }

    public function reconcileProjectCorrection(Request $request, int $payment, PaymentWorkflow $workflow): RedirectResponse
    {
        $service = BuildingPermits::forSlug((string) $request->route('permitService')) ?? abort(404);

        return $this->reconcileCorrection($payment, $workflow, $service);
    }

    private function reconcileCorrection(int $payment, PaymentWorkflow $workflow, ?BuildingPermits $service): RedirectResponse
    {
        $page = redirect()->route('admin.permit-treasury.show', $payment);
        try {
            $actor = auth('admin')->id();
            if ($service) {
                $workflow->reconcileProjectCorrection($payment, $actor, $service);
            } else {
                $workflow->reconcileRenewalCorrection($payment, $actor);
            }
        } catch (HttpExceptionInterface $exception) {
            throw $exception;
        } catch (ConnectionException|RequestException|RuntimeException) {
            return $page->withErrors(['payment' => 'Treasury could not confirm the original payment status. Replacement checkout remains on hold.']);
        }

        return $page->with('status', match (DB::table('business_permit_payment_requests')->where('id', $payment)->value('status')) {
            'provider_confirmed' => $service
                ? 'Original payment confirmed. Record the collection and official receipt in Treasury.'
                : 'Original payment confirmed. Record the collection and official receipt before applying a Treasury correction.',
            'closed_unpaid' => $service
                ? 'Provider closed the original request unpaid. Engineering can return the '.$service::NAME.' for correction.'
                : 'Provider closed the original request unpaid. Staff can return the renewal for correction.',
            default => 'Original payment is pending or requires review. Replacement checkout remains on hold.',
        });
    }

    public function correctRenewal(Request $request, int $payment, RenewalTreasuryAdjustments $adjustments): RedirectResponse
    {
        $input = $request->validate([
            'activity' => 'required|string|max:80',
            'gross_receipts' => ['required', 'string', 'regex:/\A[0-9]{1,10}(?:\.[0-9]{1,2})?\z/'],
            'reason' => 'required|string|max:1000',
        ]);
        $actor = auth('admin')->user();
        $adjustments->record($payment, $input['activity'], $this->minor($input['gross_receipts']), $input['reason'], $actor->id, $actor->name);

        return redirect()->route('admin.permit-treasury.show', $payment)->with('status', 'Renewal correction recorded. Permit release is on hold.');
    }

    public function correctProject(Request $request, int $payment, RenewalTreasuryAdjustments $adjustments): RedirectResponse
    {
        $input = $request->validate([
            'corrected_fee' => ['required', 'string', 'regex:/\A[0-9]{1,10}(?:\.[0-9]{1,2})?\z/'],
            'authority' => 'required|string|max:160',
            'reason' => 'required|string|max:1000',
        ]);
        $actor = auth('admin')->user();
        $service = BuildingPermits::forSlug((string) $request->route('permitService')) ?? abort(404);
        $adjustments->recordProject($service, $payment, $this->minor($input['corrected_fee']), $input['authority'], $input['reason'], $actor->id, $actor->name);

        return redirect()->route('admin.permit-treasury.show', $payment)->with('status', $service::NAME.' Treasury correction recorded. Permit release is on hold.');
    }

    public function generateSupplement(int $payment, RenewalTreasuryAdjustments $adjustments): RedirectResponse
    {
        $adjustments->generateQr($payment, auth('admin')->id());

        return redirect()->route('admin.permit-treasury.show', $payment)->with('status', 'Supplemental simulation QR generated.');
    }

    public function reconcileSupplement(int $payment, RenewalTreasuryAdjustments $adjustments): RedirectResponse
    {
        $adjustments->reconcile($payment, auth('admin')->id());

        return redirect()->route('admin.permit-treasury.show', $payment)->with('status', 'Supplemental simulated payment confirmed. The release hold remains in place.');
    }

    public function receiptSupplement(Request $request, int $payment, RenewalTreasuryAdjustments $adjustments): RedirectResponse
    {
        $input = $request->validate(['receipt_number' => 'required|string|max:100', 'receipt_date' => 'required|string']);
        $actor = auth('admin')->user();
        $adjustments->recordReceipt($payment, $input['receipt_number'], $input['receipt_date'], $actor->id, $actor->name);

        return redirect()->route('admin.permit-treasury.show', $payment)
            ->with('status', 'Supplemental receipt recorded. Permit release hold cleared.');
    }

    public function resolveDecrease(Request $request, int $payment, RenewalTreasuryAdjustments $adjustments): RedirectResponse
    {
        $input = $request->validate([
            'disposition' => 'required|in:credit,refund',
            'reference' => 'required|string|max:100',
            'amount' => ['required', 'string', 'regex:/\A[0-9]{1,10}(?:\.[0-9]{1,2})?\z/'],
            'confirmed' => 'accepted',
        ]);
        $actor = auth('admin')->user();
        $adjustments->resolveDecrease($payment, $input['disposition'], $input['reference'], $this->minor($input['amount']), $actor->id, $actor->name);

        return redirect()->route('admin.permit-treasury.show', $payment)
            ->with('status', 'Treasury decision recorded. Permit release hold cleared.');
    }

    private function minor(string $amount): int
    {
        [$pesos, $centavos] = array_pad(explode('.', $amount, 2), 2, '0');

        return (int) $pesos * 100 + (int) str_pad($centavos, 2, '0');
    }
}
