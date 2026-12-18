<?php

namespace App\Http\Controllers\Domain\BusinessPermits;

use App\Domain\BusinessPermits\BuildingDocumentCorrections;
use App\Domain\BusinessPermits\BuildingPermits;
use App\Domain\BusinessPermits\OfficeAuthority;
use App\Domain\BusinessPermits\OfficeCoordination;
use App\Domain\BusinessPermits\OfficeTaskAssignments;
use App\Domain\BusinessPermits\PaymentWorkflow;
use App\Domain\BusinessPermits\PermitRulePin;
use App\Domain\BusinessPermits\StaffWorkflowExecution;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class OfficeCoordinationController
{
    public function inbox(OfficeTaskAssignments $assignments, StaffWorkflowExecution $engine): View
    {
        $actor = auth()->guard('admin')->id();
        $work = DB::table('permit_office_work as work')
            ->join('permit_office_routings as routing', 'routing.id', '=', 'work.routing_id')
            ->join('business_permit_applications as applications', 'applications.id', '=', 'routing.application_id')
            ->join('permit_workflow_runs as runs', 'runs.application_id', '=', 'applications.id')
            ->whereNull('work.certified_at')->whereNull('runs.completed_at')
            ->whereNotExists(fn ($pending) => $pending->from('permit_building_document_corrections')
                ->whereColumn('work_id', 'work.id')->whereNull('resubmitted_at'))
            ->select('work.*', 'applications.id as application_id', 'applications.business_name')->get()
            ->filter(fn ($item) => $assignments->mayComplete($item, $actor))
            ->filter(function ($item) use ($engine) {
                $item->action = $engine->currentAction($item->application_id);

                return match ($item->action) {
                    'collect_office_orders' => $item->ordered_at === null
                        || app(BuildingDocumentCorrections::class)->awaitingRereview($item->application_id, $item->id),
                    'certify_office_work' => $item->ordered_at !== null,
                    default => false,
                };
            });

        return view('business-permits.staff.office-inbox', compact('work'));
    }

    public function show(int $application, StaffWorkflowExecution $engine, OfficeAuthority $authority): View
    {
        $municipality = DB::table('permit_workflow_runs as runs')->join('permit_workflow_definitions as definitions', 'definitions.id', '=', 'runs.definition_id')
            ->where('runs.application_id', $application)->value('definitions.municipality_key');
        abort_unless($municipality, 404);
        $actor = auth()->guard('admin')->id();
        $offices = DB::table('permit_offices')->where('municipality_key', $municipality)->where('active', true)->orderBy('name')->get();
        $bplo = $offices->firstWhere('code', 'bplo');
        $canRoute = $bplo && $authority->isActiveMember($municipality, $bplo->id, $actor);
        $assignments = app(OfficeTaskAssignments::class);
        $canReassign = bouncer()->hasPermission('permit-maintenance') && bouncer()->hasPermission('settings.users.edit');
        $work = DB::table('permit_office_work as work')->join('permit_office_routings as routing', 'routing.id', '=', 'work.routing_id')
            ->where('routing.application_id', $application)->select('work.*')->get()
            ->map(function ($item) use ($assignments, $authority, $municipality, $actor) {
                $item->assignment = $assignments->current($item->id);
                $item->may_act = $item->assignment
                    ? $assignments->mayComplete($item, $actor)
                    : $authority->isActiveMember($municipality, $item->office_id, $actor);
                $item->eligible_staff = $item->assignment ? DB::table('admins')->whereIn('id', $assignments->eligibleStaff($item->office_id))->pluck('name', 'id') : [];

                return $item;
            })->filter(fn ($item) => $item->may_act || ($canReassign && $item->assignment));
        $history = $canReassign ? DB::table('permit_office_assignment_events as events')
            ->leftJoin('admins as actor', 'actor.id', '=', 'events.actor_id')
            ->leftJoin('admins as assignee', 'assignee.id', '=', 'events.assignee_id')
            ->whereIn('events.work_id', $work->pluck('id'))->orderByDesc('events.id')
            ->select('events.*', 'actor.name as actor_name', 'assignee.name as assignee_name')->get() : collect();
        $action = $engine->currentAction($application);

        $pins = app(PermitRulePin::class);
        $pin = $pins->find($application);
        $correction = $pin['correction'] ?? null;
        $correctionOptions = $action === 'collect_office_orders' && $work->contains(fn ($item) => $item->may_act && $item->assignment && ! $item->ordered_at)
            ? $pins->correctionOptions($application) : [];

        $projectService = isset($pin['building']) ? BuildingPermits::forSku($pin['sku']) : null;
        $building = $projectService && $projectService::SKU === BuildingPermits::SKU;
        $requiredBuildingDocuments = $projectService ? array_intersect_key($projectService::DOCUMENTS, $pin['building']['document_hashes']) : [];
        $buildingHistory = $projectService && $work->contains(fn ($item) => $item->may_act)
            ? app(BuildingDocumentCorrections::class)->history($application)
            : collect();
        $buildingPending = $buildingHistory->firstWhere('resubmitted_at', null);
        $buildingRereview = $buildingHistory->contains(fn ($row) => $row->superseded_assessment_id && ! $row->reviewed_at);
        $canReturnApprovedBuilding = false;
        $buildingTreasuryPayment = null;
        if ($building && $action === 'collect_payment' && $work->contains(fn ($item) => $item->may_act)) {
            $payment = DB::table('business_permit_payment_requests as payments')
                ->join('business_permit_assessments as assessment', 'assessment.id', '=', 'payments.assessment_id')
                ->where('assessment.application_id', $application)->where('assessment.status', 'approved')->first(['payments.*']);
            $canReturnApprovedBuilding = PaymentWorkflow::canReturnForCorrection($payment);
            if (! $canReturnApprovedBuilding && $payment?->attempt_reference && in_array($payment->status, ['awaiting_payment', 'review_required'], true)) {
                $buildingTreasuryPayment = $payment->id;
            }
        }

        return view('business-permits.staff.offices', compact('building', 'projectService', 'requiredBuildingDocuments', 'buildingHistory', 'buildingPending', 'buildingRereview', 'canReturnApprovedBuilding', 'buildingTreasuryPayment', 'correctionOptions', 'correction', 'application', 'municipality', 'offices', 'canRoute', 'work', 'action', 'canReassign', 'history'));
    }

    public function update(Request $request, int $application, OfficeCoordination $coordination): RedirectResponse
    {
        $actor = auth()->guard('admin')->id();
        $action = $request->validate(['action' => 'required|in:route,order,certify,reassign,correct-classification,correct-document,correct-approved-document'])['action'];
        if ($action === 'route') {
            $data = $request->validate(['context' => 'required|string|max:255', 'instructions' => 'required|array', 'instructions.*' => 'nullable|string|max:255']);
            $coordination->route($application, $actor, $data['context'], array_filter($data['instructions'], fn ($value) => filled($value)));
        } elseif ($action === 'reassign') {
            abort_unless(bouncer()->hasPermission('permit-maintenance') && bouncer()->hasPermission('settings.users.edit'), 403);
            $data = $request->validate(['office' => 'required|integer', 'assignee' => 'nullable|integer|min:1', 'reason' => 'required|string|max:255']);
            $coordination->reassign($application, (int) $data['office'], $actor, $data['reason'], filled($data['assignee'] ?? null) ? (int) $data['assignee'] : null);
        } elseif ($action === 'correct-classification') {
            $data = $request->validate(['office' => 'required|integer', 'sku' => 'required|string|max:255', 'reason' => 'required|string|max:255']);
            $coordination->correctClassification($application, (int) $data['office'], $actor, $data['sku'], $data['reason']);

            return redirect()->route('admin.business-permits.offices', $application)->with('status', 'Classification correction recorded.');
        } elseif ($action === 'correct-approved-document') {
            $data = $request->validate(['kind' => 'required|string', 'reason' => 'required|string|max:2000']);
            $assessment = DB::table('business_permit_assessments')->where('application_id', $application)->where('status', 'approved')->first(['id']);
            abort_unless($assessment, 404);
            app(BuildingDocumentCorrections::class)->requestAfterApproval($assessment->id, (int) $actor, auth('admin')->user()->name, $data['kind'], $data['reason']);

            return redirect()->route('admin.business-permits.offices', $application)->with('status', 'Approved assessment superseded. Document correction requested.');
        } elseif ($action === 'correct-document') {
            $data = $request->validate(['kind' => 'required|string', 'reason' => 'required|string|max:2000']);
            app(BuildingDocumentCorrections::class)->request($application, (int) $actor, auth('admin')->user()->name, $data['kind'], $data['reason']);

            return redirect()->route('admin.business-permits.offices', $application)->with('status', 'Document correction requested.');
        } elseif ($action === 'order') {
            $data = $request->validate(['office' => 'required|integer', 'amount' => 'required|string', 'reference' => 'required|string|max:255']);
            $coordination->order($application, (int) $data['office'], $actor, $data['amount'], $data['reference']);
        } else {
            $data = $request->validate(['office' => 'required|integer', 'note' => 'required|string|max:255']);
            $coordination->certify($application, (int) $data['office'], $actor, $data['note']);
        }

        return redirect()->route('admin.business-permits.offices', $application)->with('status', 'Office work recorded.');
    }
}
