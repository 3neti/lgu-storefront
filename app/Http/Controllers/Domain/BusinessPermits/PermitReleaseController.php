<?php

namespace App\Http\Controllers\Domain\BusinessPermits;

use App\Domain\BusinessPermits\PermitIssuanceWorkflow;
use App\Domain\BusinessPermits\PermitReleaseWorkflow;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class PermitReleaseController extends Controller
{
    public function index(): View
    {
        $applications = DB::table('business_permit_applications as applications')
            ->join('business_permit_assessments as assessments', 'assessments.application_id', '=', 'applications.id')
            ->join('business_permit_payment_requests as payments', 'payments.assessment_id', '=', 'assessments.id')
            ->join('business_permit_collections as collections', 'collections.payment_id', '=', 'payments.id')
            ->join('business_permit_receipts as receipts', 'receipts.collection_id', '=', 'collections.id')
            ->leftJoin('business_permit_authorizations as authorizations', 'authorizations.application_id', '=', 'applications.id')
            ->where('payments.status', 'provider_confirmed')
            ->select('applications.id', 'applications.business_name', 'applications.fee_name', 'receipts.receipt_number', 'authorizations.authorized_at', 'authorizations.released_at')
            ->orderByDesc('applications.id')->paginate(20);

        return view('business-permits.release-index', compact('applications'));
    }

    public function show(int $application): View
    {
        $record = DB::table('business_permit_applications as applications')
            ->join('business_permit_assessments as assessments', 'assessments.application_id', '=', 'applications.id')
            ->join('business_permit_payment_requests as payments', 'payments.assessment_id', '=', 'assessments.id')
            ->join('business_permit_collections as collections', 'collections.payment_id', '=', 'payments.id')
            ->join('business_permit_receipts as receipts', 'receipts.collection_id', '=', 'collections.id')
            ->where('applications.id', $application)->where('payments.status', 'provider_confirmed')
            ->select('applications.id', 'applications.business_name', 'applications.owner_name', 'applications.fee_name', 'receipts.receipt_number', 'receipts.receipt_date')->first();
        abort_unless($record, 404);
        $authorization = DB::table('business_permit_authorizations')->where('application_id', $application)->first();
        $issuance = $authorization ? DB::table('business_permit_issuances')->where('authorization_id', $authorization->id)->first() : null;

        return view('business-permits.release-show', compact('record', 'authorization', 'issuance'));
    }

    public function issue(Request $request, int $application, PermitIssuanceWorkflow $workflow): RedirectResponse
    {
        $actor = auth()->guard('admin')->user();
        $workflow->issue($application, $request->only(['permit_number', 'issued_on', 'valid_from', 'valid_until', 'municipality', 'signatory_name', 'signatory_title', 'heading', 'statement', 'issue_confirmed']), $actor->id, $actor->name);

        return redirect()->route('admin.permit-release.show', $application)->with('status', 'Permit issued. Print the document for the municipal signatory.');
    }

    public function authorizePermit(Request $request, int $application, PermitReleaseWorkflow $workflow): RedirectResponse
    {
        $data = $request->validate(['authorization_reference' => ['required', 'string', 'max:255'], 'requirements_confirmed' => ['accepted']]);
        $actor = auth()->guard('admin')->user();
        $workflow->authorize($application, $data['authorization_reference'], true, $actor->id, $actor->name);

        return redirect()->route('admin.permit-release.show', $application)->with('status', 'Permit authorization recorded.');
    }

    public function release(Request $request, int $application, PermitReleaseWorkflow $workflow): RedirectResponse
    {
        $data = $request->validate(['permit_number' => ['required', 'string', 'max:100'], 'released_to' => ['required', 'string', 'max:255'], 'handover_confirmed' => ['accepted']]);
        $actor = auth()->guard('admin')->user();
        $workflow->release($application, $data['permit_number'], $data['released_to'], $actor->id, $actor->name);

        return redirect()->route('admin.permit-release.show', $application)->with('status', 'Permit release recorded.');
    }
}
