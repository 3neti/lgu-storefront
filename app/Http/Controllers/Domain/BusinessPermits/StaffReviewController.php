<?php

namespace App\Http\Controllers\Domain\BusinessPermits;

use App\Domain\BusinessPermits\ApplicationStatus;
use App\Domain\BusinessPermits\ApplicationWorkflow;
use App\Domain\BusinessPermits\BusinessPermitApplication;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class StaffReviewController extends Controller
{
    public function index(): View
    {
        $applications = BusinessPermitApplication::query()->whereIn('status', [ApplicationStatus::Submitted->value, ApplicationStatus::UnderReview->value])->orderBy('updated_at')->orderBy('id')->paginate(20);

        return view('business-permits.staff.index', compact('applications'));
    }

    public function show(BusinessPermitApplication $businessPermit): View
    {
        abort_if($businessPermit->status === ApplicationStatus::Draft, 404);
        $events = DB::table('business_permit_application_events')->where('application_id', $businessPermit->id)->orderBy('id')->get();

        $documents = [];
        if (app()->environment('testing') && config('permit-walkthrough.supporting_documents')) {
            $signed = DB::table('permit_declarations')->where('application_id', $businessPermit->id)
                ->latest('id')->value('declaration');
            $documents = json_decode($signed ?? '{}', true)['supporting_documents'] ?? [];
        }

        return view('business-permits.staff.show', [
            'application' => $businessPermit,
            'events' => $events,
            'hasWorkflow' => DB::table('permit_workflow_runs')->where('application_id', $businessPermit->id)->exists(),
            'supportingDocumentLabels' => array_column($documents, 'label'),
        ]);
    }

    public function update(Request $request, BusinessPermitApplication $businessPermit, ApplicationWorkflow $workflow): RedirectResponse
    {
        $data = $request->validate([
            'status' => ['required', Rule::in([ApplicationStatus::UnderReview->value, ApplicationStatus::ChangesRequested->value, ApplicationStatus::Reviewed->value])],
            'note' => ['nullable', 'string', 'max:2000'],
        ]);
        $staff = auth()->guard('admin')->user();
        $workflow->review($businessPermit->id, ApplicationStatus::from($data['status']), $staff->id, $staff->name, $data['note'] ?? null);

        return redirect()->route('admin.business-permits.show', $businessPermit)->with('status', 'Application status updated.');
    }
}
