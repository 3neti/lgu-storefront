<?php

namespace App\Http\Controllers;

use App\Domain\BusinessPermits\ApplicationStatus;
use App\Domain\BusinessPermits\ApplicationWorkflow;
use App\Domain\BusinessPermits\AssessmentWorkflow;
use App\Domain\BusinessPermits\BuildingDocumentCorrections;
use App\Domain\BusinessPermits\BuildingPermits;
use App\Domain\BusinessPermits\BusinessPermitApplication;
use App\Domain\BusinessPermits\OfficeTaskAssignments;
use App\Domain\BusinessPermits\PermitClassifications;
use App\Domain\BusinessPermits\PermitDeclaration;
use App\Domain\BusinessPermits\PermitInbox;
use App\Domain\BusinessPermits\PermitQuestionIntake;
use App\Domain\BusinessPermits\PermitRenewals;
use App\Domain\BusinessPermits\PermitRulePin;
use App\Domain\BusinessPermits\ReceiptDocument;
use App\Domain\BusinessPermits\RenewalTreasuryAdjustments;
use App\Domain\BusinessPermits\StaffWorkflowExecution;
use App\Http\Requests\SaveBusinessPermitApplicationRequest;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class BusinessPermitApplicationController extends Controller
{
    public function index(Request $request, PermitQuestionIntake $intake, PermitInbox $inbox, PermitRenewals $renewals): View
    {
        $pending = $request->session()->get(PermitQuestionIntake::SESSION_KEY);
        if ($pending) {
            try {
                if ($pending['expires'] >= now()->timestamp) {
                    $intake->claim($pending, (int) auth('customer')->id());
                    $request->session()->flash('status', 'Your answers are saved in a new application draft.');
                } else {
                    $request->session()->flash('status', 'Your application setup expired. Choose your classification again to start a draft.');
                }
            } catch (ValidationException $exception) {
                $request->session()->flash('status', $exception->getMessage());
            }
            $request->session()->forget(PermitQuestionIntake::SESSION_KEY);
        }

        $applications = BusinessPermitApplication::query()->where('customer_id', auth()->guard('customer')->id())->latest('id')->get();

        $released = DB::table('business_permit_authorizations')->whereIn('application_id', $applications->modelKeys())
            ->whereNotNull('released_at')->pluck('application_id')->flip();

        $unread = $inbox->messages(auth('customer')->id())->whereNull('reads.read_at')->count();

        $priorPermits = $renewals->enabled()
            ? DB::table('permit_prior_imports')->where('customer_id', auth('customer')->id())
                ->latest('id')->get(['id', 'permit_number', 'valid_until', 'details'])
            : collect();

        return view('business-permits.index', compact('applications', 'released', 'unread', 'priorPermits'));
    }

    public function create(Request $request): View
    {
        abort_if(app(PermitClassifications::class)->retired((string) $request->query('fee')), 404);
        $product = DB::table('product_flat')->where('sku', $request->query('fee'))->where('sku', 'like', 'MAYOR-%')
            ->where('channel', core()->getCurrentChannel()->code)->where('locale', app()->getLocale())
            ->where('status', 1)->where('visible_individually', 1)->first();

        abort_unless($product, 404);

        return view('business-permits.form', ['application' => new BusinessPermitApplication, 'product' => $product]);
    }

    public function renewImported(int $prior, PermitRenewals $renewals): RedirectResponse
    {
        $draft = $renewals->startImported($prior, (int) auth('customer')->id());

        return redirect()->route('business-permits.edit', $draft);
    }

    public function renew(BusinessPermitApplication $businessPermit, PermitRenewals $renewals): RedirectResponse
    {
        $draft = $renewals->start($businessPermit->id, (int) auth('customer')->id());

        return redirect()->route('business-permits.edit', $draft);
    }

    public function store(SaveBusinessPermitApplicationRequest $request): RedirectResponse
    {
        abort_if(app(PermitClassifications::class)->retired((string) $request->input('fee')), 404);
        $product = DB::table('product_flat')->where('sku', $request->input('fee'))->where('sku', 'like', 'MAYOR-%')
            ->where('channel', core()->getCurrentChannel()->code)->where('locale', app()->getLocale())
            ->where('status', 1)->where('visible_individually', 1)->first();

        abort_unless($product, 404);

        $application = new BusinessPermitApplication($request->safe()->except('fee'));
        $application->customer_id = auth()->guard('customer')->id();
        $application->fee_sku = $product->sku;
        $application->fee_name = $product->name;
        $application->save();

        return redirect()->route('business-permits.edit', $application)->with('status', 'Your draft has been saved. It has not been submitted.');
    }

    public function edit(BusinessPermitApplication $businessPermit, ReceiptDocument $receipts): View
    {
        $this->ensureOwnership($businessPermit);

        $correction = DB::table('business_permit_application_events')->where('application_id', $businessPermit->id)->where('to_status', 'changes_requested')->latest('id')->value('note');

        $paymentId = DB::table('business_permit_payment_requests as payments')->join('business_permit_assessments as assessments', 'assessments.id', '=', 'payments.assessment_id')->where('assessments.application_id', $businessPermit->id)->where('assessments.status', 'approved')->value('payments.id');

        $permit = DB::table('business_permit_authorizations')->where('application_id', $businessPermit->id)->first();

        $receiptAvailable = $receipts->available($businessPermit->id);
        $permitPending = null;
        if ($receiptAvailable && ! $permit?->released_at) {
            $action = app(StaffWorkflowExecution::class)->currentAction($businessPermit->id);
            $permitPending = match ($action) {
                'certify_office_work' => 'Waiting for post-payment certification from the assigned offices.',
                'authorize_permit' => 'Waiting for municipal authorization.',
                'issue_permit' => 'Waiting for the permitting office to issue the permit.',
                'release_permit' => 'Waiting for the permitting office to release the permit.',
                default => $permit ? 'Waiting for permit issuance or release.' : 'Waiting for municipal authorization.',
            };

            if ($action === 'certify_office_work') {
                $offices = DB::table('permit_office_work as work')
                    ->join('permit_office_routings as routing', 'routing.id', '=', 'work.routing_id')
                    ->where('routing.application_id', $businessPermit->id)->whereNull('work.certified_at')
                    ->orderBy('work.office_name')->distinct()->pluck('work.office_name');
                if ($offices->isNotEmpty()) {
                    $permitPending = 'Waiting for post-payment certification from '.$offices->join(', ', ' and ').'.';
                }
            }
        }

        $project = BuildingPermits::forSku($businessPermit->fee_sku);
        if (($businessPermit->isRenewal() || $project) && app(RenewalTreasuryAdjustments::class)->holdsRelease($businessPermit->id)) {
            $permitPending = $project ? $project->treasuryHoldMessage()
                : 'Permit release is on hold for a Treasury renewal correction.';
        }

        $officeTask = DB::table('permit_office_work as work')
            ->join('permit_office_routings as routing', 'routing.id', '=', 'work.routing_id')
            ->where('routing.application_id', $businessPermit->id)->where(fn ($waiting) => $waiting->whereNull('work.ordered_at')
            ->orWhereExists(fn ($review) => $review->from('permit_building_document_corrections')
                ->whereColumn('work_id', 'work.id')->whereNotNull('superseded_assessment_id')->whereNull('reviewed_at')))
            ->select('work.id', 'work.office_name')->first();
        $officeAssignment = $officeTask ? app(OfficeTaskAssignments::class)->current($officeTask->id) : null;

        $rulePin = app(PermitRulePin::class)->find($businessPermit->id);
        $questionRevision = $businessPermit->question_revision_id
            ? DB::table('permit_question_revisions')->find($businessPermit->question_revision_id) : null;
        $intakeQuestions = app(PermitDeclaration::class)->questions($businessPermit, $questionRevision);
        $renewals = app(PermitRenewals::class);
        $canRenew = BuildingPermits::forSku($businessPermit->fee_sku) === null && $renewals->enabled() && $permit?->released_at && $renewals->releasedIssuance($businessPermit->id);

        $renewalAssessment = null;
        if ($businessPermit->isRenewal()) {
            $approved = DB::table('business_permit_assessments')->where('application_id', $businessPermit->id)
                ->where('status', 'approved')->first();
            if ($approved) {
                app(AssessmentWorkflow::class)->assertApprovedSnapshot($approved);
                $renewalAssessment = json_decode($approved->snapshot_data, true, flags: JSON_THROW_ON_ERROR);
            }
        }

        return view('business-permits.form', [
            'application' => $businessPermit, 'product' => null, 'intakeQuestions' => $intakeQuestions,
            'rulePin' => $rulePin, 'correction' => $correction, 'paymentId' => $paymentId, 'permit' => $permit,
            'canRenew' => $canRenew, 'renewalAssessment' => $renewalAssessment,
            'buildingCorrection' => BuildingPermits::forSku($businessPermit->fee_sku)
                ? app(BuildingDocumentCorrections::class)->pending($businessPermit->id) : null,
            'receiptAvailable' => $receiptAvailable, 'permitPending' => $permitPending,
            'officeTask' => $officeTask, 'officeAssignment' => $officeAssignment,
            'asksAboutAlterations' => ! $businessPermit->isRenewal() && $businessPermit->status === ApplicationStatus::Draft
                && app(PermitRulePin::class)->asksAboutAlterations($businessPermit->fee_sku, (int) $businessPermit->customer_id),
        ]);
    }

    public function update(SaveBusinessPermitApplicationRequest $request, BusinessPermitApplication $businessPermit, ApplicationWorkflow $workflow): RedirectResponse
    {
        $this->ensureOwnership($businessPermit);
        $workflow->saveDraft($businessPermit->id, auth()->guard('customer')->id(), $request->validated());

        return redirect()->route('business-permits.edit', $businessPermit)->with('status', 'Your draft has been saved. It has not been submitted.');
    }

    private function ensureOwnership(BusinessPermitApplication $application): void
    {
        abort_unless($application->customer_id === auth()->guard('customer')->id(), 404);
    }
}
