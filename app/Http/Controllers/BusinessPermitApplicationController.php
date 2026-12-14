<?php

namespace App\Http\Controllers;

use App\Domain\BusinessPermits\ApplicationStatus;
use App\Domain\BusinessPermits\ApplicationWorkflow;
use App\Domain\BusinessPermits\BusinessPermitApplication;
use App\Domain\BusinessPermits\OfficeTaskAssignments;
use App\Domain\BusinessPermits\PermitRulePin;
use App\Http\Requests\SaveBusinessPermitApplicationRequest;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class BusinessPermitApplicationController extends Controller
{
    public function index(): View
    {
        $applications = BusinessPermitApplication::query()->where('customer_id', auth()->guard('customer')->id())->latest('id')->get();

        return view('business-permits.index', compact('applications'));
    }

    public function create(Request $request): View
    {
        $product = DB::table('product_flat')->where('sku', $request->query('fee'))->where('sku', 'like', 'MAYOR-%')
            ->where('channel', core()->getCurrentChannel()->code)->where('locale', app()->getLocale())
            ->where('status', 1)->where('visible_individually', 1)->first();

        abort_unless($product, 404);

        return view('business-permits.form', ['application' => new BusinessPermitApplication, 'product' => $product]);
    }

    public function store(SaveBusinessPermitApplicationRequest $request): RedirectResponse
    {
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

    public function edit(BusinessPermitApplication $businessPermit): View
    {
        $this->ensureOwnership($businessPermit);

        $correction = DB::table('business_permit_application_events')->where('application_id', $businessPermit->id)->where('to_status', 'changes_requested')->latest('id')->value('note');

        $paymentId = DB::table('business_permit_payment_requests as payments')->join('business_permit_assessments as assessments', 'assessments.id', '=', 'payments.assessment_id')->where('assessments.application_id', $businessPermit->id)->value('payments.id');

        $permit = DB::table('business_permit_authorizations')->where('application_id', $businessPermit->id)->first();

        $receiptAvailable = DB::table('permit_instant_checkouts')->where('application_id', $businessPermit->id)->whereNotNull('receipt_pdf')->whereNotNull('fulfilled_at')->exists();

        $officeTask = DB::table('permit_office_work as work')
            ->join('permit_office_routings as routing', 'routing.id', '=', 'work.routing_id')
            ->where('routing.application_id', $businessPermit->id)->whereNull('work.ordered_at')
            ->select('work.id', 'work.office_name')->first();
        $officeAssignment = $officeTask ? app(OfficeTaskAssignments::class)->current($officeTask->id) : null;

        $rulePin = app(PermitRulePin::class)->find($businessPermit->id);

        return view('business-permits.form', ['rulePin' => $rulePin, 'application' => $businessPermit, 'product' => null, 'correction' => $correction, 'paymentId' => $paymentId, 'permit' => $permit, 'receiptAvailable' => $receiptAvailable, 'officeTask' => $officeTask, 'officeAssignment' => $officeAssignment, 'asksAboutAlterations' => $businessPermit->status === ApplicationStatus::Draft && app(PermitRulePin::class)->asksAboutAlterations($businessPermit->fee_sku)]);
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
