<?php

namespace App\Http\Controllers\Domain\BusinessPermits;

use App\Domain\BusinessPermits\OfficeAuthority;
use App\Domain\BusinessPermits\OfficeCoordination;
use App\Domain\BusinessPermits\StaffWorkflowExecution;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class OfficeCoordinationController
{
    public function show(int $application, StaffWorkflowExecution $engine, OfficeAuthority $authority): View
    {
        $municipality = DB::table('permit_workflow_runs as runs')->join('permit_workflow_definitions as definitions', 'definitions.id', '=', 'runs.definition_id')
            ->where('runs.application_id', $application)->value('definitions.municipality_key');
        abort_unless($municipality, 404);
        $actor = auth()->guard('admin')->id();
        $offices = DB::table('permit_offices')->where('municipality_key', $municipality)->where('active', true)->orderBy('name')->get();
        $bplo = $offices->firstWhere('code', 'bplo');
        $canRoute = $bplo && $authority->isActiveMember($municipality, $bplo->id, $actor);
        $work = DB::table('permit_office_work as work')->join('permit_office_routings as routing', 'routing.id', '=', 'work.routing_id')
            ->where('routing.application_id', $application)->select('work.*')->get()
            ->filter(fn ($item) => $authority->isActiveMember($municipality, $item->office_id, $actor));
        $action = $engine->currentAction($application);

        return view('business-permits.staff.offices', compact('application', 'offices', 'canRoute', 'work', 'action'));
    }

    public function update(Request $request, int $application, OfficeCoordination $coordination): RedirectResponse
    {
        $actor = auth()->guard('admin')->id();
        $action = $request->validate(['action' => 'required|in:route,order,certify'])['action'];
        if ($action === 'route') {
            $data = $request->validate(['context' => 'required|string|max:255', 'instructions' => 'required|array', 'instructions.*' => 'nullable|string|max:255']);
            $coordination->route($application, $actor, $data['context'], array_filter($data['instructions'], fn ($value) => filled($value)));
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
