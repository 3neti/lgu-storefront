<?php

namespace App\Http\Controllers\Domain\BusinessPermits;

use App\Domain\BusinessPermits\ApplicationStatus;
use App\Domain\BusinessPermits\ApplicationWorkflow;
use App\Domain\BusinessPermits\AssessmentWorkflow;
use App\Domain\BusinessPermits\LocalPermitSimulation;
use App\Domain\BusinessPermits\PermitRulePin;
use App\Domain\BusinessPermits\XChangePartnerClient;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class AssessmentController extends Controller
{
    public function index(): View
    {
        $applications = DB::table('business_permit_applications as applications')
            ->leftJoin('business_permit_assessments as assessments', fn ($join) => $join
                ->on('assessments.application_id', '=', 'applications.id')->where('assessments.status', '!=', 'superseded'))
            ->where('applications.status', ApplicationStatus::Reviewed->value)
            ->select('applications.id', 'applications.business_name', 'applications.fee_name', 'assessments.id as assessment_id', 'assessments.status as assessment_status')
            ->selectSub(DB::table('permit_office_work as work')
                ->join('permit_office_routings as routing', 'routing.id', '=', 'work.routing_id')
                ->whereColumn('routing.application_id', 'applications.id')->where(fn ($waiting) => $waiting->whereNull('work.ordered_at')
                ->orWhereExists(fn ($review) => $review->from('permit_building_document_corrections')
                    ->whereColumn('work_id', 'work.id')->whereNotNull('superseded_assessment_id')->whereNull('reviewed_at')))
                ->orderBy('work.office_name')->limit(1)->select('work.office_name'), 'waiting_for_office')
            ->orderBy('applications.id')->paginate(20);

        return view('business-permits.assessments.index', compact('applications'));
    }

    public function start(int $businessPermit, AssessmentWorkflow $workflow): RedirectResponse
    {
        $actor = auth()->guard('admin')->user();
        $id = $workflow->start($businessPermit, $actor->id, $actor->name);

        return redirect()->route('admin.permit-assessments.show', $id)->with('status', 'Assessment draft started.');
    }

    public function show(int $assessment): View
    {
        $record = DB::table('business_permit_assessments as assessments')
            ->join('business_permit_applications as applications', 'applications.id', '=', 'assessments.application_id')
            ->where('assessments.id', $assessment)->select('assessments.*', 'applications.business_name', 'applications.fee_name')->first();
        abort_unless($record, 404);
        $pin = app(PermitRulePin::class)->find($record->application_id);
        $correction = $pin['correction'] ?? null;
        $renewal = $record->status === 'superseded'
            ? (json_decode($record->snapshot_data, true, flags: JSON_THROW_ON_ERROR)['renewal'] ?? null)
            : ($pin['renewal'] ?? null);
        $client = $renewal ? app(XChangePartnerClient::class) : null;
        $renewalSimulation = $client instanceof LocalPermitSimulation && $client->renewalCheckoutEnabled($record);
        $measuredFees = $pin['measured_fee_evidence'] ?? null;
        $lines = DB::table('business_permit_assessment_lines')->where('assessment_id', $assessment)->orderBy('id')->get();
        $total = DB::table('business_permit_assessment_lines')->where('assessment_id', $assessment)->whereNull('voided_at')->selectRaw('COALESCE(SUM(amount), 0) as total')->value('total');
        $events = DB::table('business_permit_assessment_events')->where('assessment_id', $assessment)->orderBy('id')->get();

        $payment = DB::table('business_permit_payment_requests')->where('assessment_id', $assessment)->first();

        return view('business-permits.assessments.show', compact('record', 'correction', 'lines', 'total', 'events', 'payment', 'measuredFees', 'renewal', 'renewalSimulation'));
    }

    public function requestRenewalCorrection(Request $request, int $assessment, ApplicationWorkflow $workflow): RedirectResponse
    {
        $input = $request->validate(['reason' => 'required|string|max:1000']);
        $actor = auth('admin')->user();
        $applicationId = $workflow->requestRenewalCorrection($assessment, $actor->id, $actor->name, $input['reason']);

        return redirect()->route('admin.business-permits.show', $applicationId)
            ->with('status', 'Renewal returned for correction. Any unpaid checkout was canceled.');
    }

    public function addLine(Request $request, int $assessment, AssessmentWorkflow $workflow): RedirectResponse
    {
        $actor = auth()->guard('admin')->user();
        $workflow->addLine($assessment, $request->only(['description', 'amount', 'source_reference']), $actor->id, $actor->name);

        return redirect()->route('admin.permit-assessments.show', $assessment)->with('status', 'Assessment line added.');
    }

    public function assignReceiptGroup(Request $request, int $assessment, int $line, AssessmentWorkflow $workflow): RedirectResponse
    {
        $data = $request->validate(['receipt_group' => 'nullable|string|max:48']);
        $actor = auth()->guard('admin')->user();
        $workflow->assignReceiptGroup($assessment, $line, $data['receipt_group'] ?? null, $actor->id, $actor->name);

        return back()->with('status', 'Receipt group saved on the draft charge.');
    }

    public function voidLine(int $assessment, int $line, AssessmentWorkflow $workflow): RedirectResponse
    {
        $actor = auth()->guard('admin')->user();
        $workflow->voidLine($assessment, $line, $actor->id, $actor->name);

        return redirect()->route('admin.permit-assessments.show', $assessment)->with('status', 'Assessment line voided.');
    }

    public function submit(int $assessment, AssessmentWorkflow $workflow): RedirectResponse
    {
        $actor = auth()->guard('admin')->user();
        $workflow->submit($assessment, $actor->id, $actor->name);

        return redirect()->route('admin.permit-assessments.show', $assessment)->with('status', 'Assessment submitted for verification and locked.');
    }

    public function verify(int $assessment, AssessmentWorkflow $workflow): RedirectResponse
    {
        $actor = auth()->guard('admin')->user();
        $workflow->verify($assessment, $actor->id, $actor->name);

        return redirect()->route('admin.permit-assessments.show', $assessment)->with('status', 'Assessment verified and awaiting approval.');
    }

    public function approve(int $assessment, AssessmentWorkflow $workflow): RedirectResponse
    {
        $actor = auth()->guard('admin')->user();
        $workflow->approve($assessment, $actor->id, $actor->name);

        return redirect()->route('admin.permit-assessments.show', $assessment)->with('status', 'Assessment approved. Payment and permit issuance are separate steps.');
    }
}
