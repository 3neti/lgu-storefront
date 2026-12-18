<?php

namespace App\Domain\BusinessPermits;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class OfficeCoordination
{
    public function __construct(private StaffWorkflowExecution $workflow, private OfficeAuthority $authority) {}

    /** @param array<int, string> $instructionsByOffice */
    public function route(int $applicationId, int $actorId, string $context, array $instructionsByOffice): void
    {
        Validator::make(['context' => $context, 'offices' => $instructionsByOffice], [
            'context' => 'required|string|max:255', 'offices' => 'required|array|min:1|max:50',
            'offices.*' => 'required|string|max:255',
        ])->validate();
        DB::transaction(function () use ($applicationId, $actorId, $context, $instructionsByOffice) {
            $municipality = $this->municipality($applicationId, 'route_offices');
            $bplo = DB::table('permit_offices')->where('municipality_key', $municipality)->where('code', 'bplo')->value('id');
            if ($actorId === PermitSystemActor::ID) {
                $pin = app(PermitRulePin::class)->find($applicationId);
                $engineering = DB::table('permit_offices')->where('municipality_key', $municipality)->where('code', 'engineering')->value('id');
                abort_unless($engineering && ! empty($pin['tasks']) && array_keys($instructionsByOffice) === [(int) $engineering], 403);
            } else {
                abort_unless($bplo && $this->authority->isActiveMember($municipality, $bplo, $actorId), 403);
            }
            $routing = DB::table('permit_office_routings')->insertGetId([
                'application_id' => $applicationId, 'routed_by' => $actorId, 'context' => $context, 'created_at' => now(),
            ]);
            foreach ($instructionsByOffice as $officeId => $instructions) {
                $office = DB::table('permit_offices')->where('municipality_key', $municipality)->where('active', true)->find($officeId);
                $this->require($office !== null, 'Select an active municipal office.');
                $workId = DB::table('permit_office_work')->insertGetId([
                    'routing_id' => $routing, 'office_id' => $office->id, 'office_name' => $office->name, 'instructions' => $instructions,
                ]);
                if ($actorId === PermitSystemActor::ID) {
                    app(OfficeTaskAssignments::class)->record($workId, $office->id, $actorId, $context);
                }
            }
            $this->workflow->record($applicationId, 'route_offices', 'routed', $routing);
        });
    }

    public function routePinnedEngineering(int $applicationId): void
    {
        $municipality = $this->municipality($applicationId, 'route_offices');
        $office = DB::table('permit_offices')->where('municipality_key', $municipality)->where('code', 'engineering')->where('active', true)->value('id');
        $this->require((bool) $office, 'An active Engineering office is required.');
        $pin = app(PermitRulePin::class)->find($applicationId);
        $instructions = 'Site visit: confirm the alterations to the premises and record the outcome.';
        if (isset($pin['building'])) {
            $documents = array_intersect_key((BuildingPermits::forSku($pin['sku']))::DOCUMENTS, $pin['building']['document_hashes']);
            $instructions = 'Review the submitted '.implode(', ', array_map('strtolower', $documents)).', then record the Engineering outcome.';
        }
        $this->route($applicationId, PermitSystemActor::ID, 'Published rule revision #'.$pin['revision_id'], [(int) $office => $instructions]);
    }

    public function order(int $applicationId, int $officeId, int $actorId, string $amount, string $reference): void
    {
        Validator::make(compact('amount', 'reference'), [
            'amount' => ['required', 'regex:/\A(?:0|[1-9][0-9]{0,9})\.[0-9]{2}\z/'],
            'reference' => 'required|string|max:255',
        ])->validate();
        DB::transaction(function () use ($applicationId, $officeId, $actorId, $amount, $reference) {
            $municipality = $this->municipality($applicationId, 'collect_office_orders');
            $work = $this->work($applicationId, $officeId, $actorId, $municipality);
            if ($pin = app(PermitRulePin::class)->find($applicationId)) {
                if (isset($pin['building'])) {
                    app(BuildingDocumentCorrections::class)->requireComplete($applicationId);
                }
                $this->require($amount === '0.00', isset($pin['building'])
                    ? 'The commissioned Engineering review has no additional fee.' : 'The commissioned site visit has no additional fee.');
            }
            if (isset($pin['building']) && app(BuildingDocumentCorrections::class)->awaitingRereview($applicationId, $work->id)) {
                app(BuildingDocumentCorrections::class)->completeRereview($applicationId, $work->id, $actorId, $reference);

                return;
            }
            $this->require($work->ordered_at === null, 'This office outcome has already been recorded.');
            DB::table('permit_office_work')->where('id', $work->id)->update([
                'amount' => $amount, 'order_reference' => $reference, 'ordered_by' => $actorId, 'ordered_at' => now(),
            ]);
            if (isset($pin['building'])) {
                app(BuildingDocumentCorrections::class)->recordInitialReview($applicationId, $work->id, $actorId, $reference);
            }
            if (! DB::table('permit_office_work')->where('routing_id', $work->routing_id)->whereNull('ordered_at')->exists()) {
                $this->workflow->record($applicationId, 'collect_office_orders', 'completed', $work->routing_id);
            }
        });
    }

    public function correctClassification(int $applicationId, int $officeId, int $actorId, string $sku, string $reason): void
    {
        Validator::make(compact('sku', 'reason'), ['sku' => 'required|string|max:255', 'reason' => 'required|string|max:255'])->validate();
        DB::transaction(function () use ($applicationId, $officeId, $actorId, $sku, $reason) {
            $municipality = $this->municipality($applicationId, 'collect_office_orders');
            $work = $this->work($applicationId, $officeId, $actorId, $municipality);
            $office = DB::table('permit_offices')->find($officeId);
            $this->require($office?->code === 'engineering' && $work->ordered_at === null
                && ! DB::table('business_permit_assessments')->where('application_id', $applicationId)->exists(), 'Correct the classification before closing Engineering work or starting assessment.');
            $pins = app(PermitRulePin::class);
            $pin = $pins->find($applicationId);
            $choice = $pins->correctionOptions($applicationId)[$sku] ?? null;
            $this->require($choice !== null, 'Choose an eligible correction from the pinned rule revision.');
            // Preserve the already required field work. A change of fee classification does not satisfy the site visit.
            $choice['tasks'] = $pin['tasks'];
            $snapshot = json_encode($choice, JSON_THROW_ON_ERROR);
            DB::table('permit_classification_corrections')->insert([
                'application_id' => $applicationId, 'work_id' => $work->id, 'revision_id' => $pin['revision_id'],
                'actor_id' => $actorId, 'previous_sku' => $pin['sku'], 'corrected_sku' => $sku,
                'corrected_name' => $choice['classification_name'], 'reason' => $reason,
                'effective_rules' => $snapshot, 'effective_hash' => hash('sha256', $snapshot), 'created_at' => now(),
            ]);
        });
    }

    public function reassign(int $applicationId, int $officeId, int $actorId, string $reason, ?int $assignee): void
    {
        DB::transaction(function () use ($applicationId, $officeId, $actorId, $reason, $assignee) {
            BusinessPermitApplication::query()->lockForUpdate()->findOrFail($applicationId);
            $stage = $this->workflow->currentAction($applicationId);
            $this->require(in_array($stage, ['collect_office_orders', 'certify_office_work'], true), 'The office task is not open.');
            $work = $this->workForOffice($applicationId, $officeId);
            $this->require(($stage === 'collect_office_orders' ? ($work->ordered_at === null || app(BuildingDocumentCorrections::class)->awaitingRereview($applicationId, $work->id)) : $work->certified_at === null) && app(OfficeTaskAssignments::class)->current($work->id) !== null, 'This task is unavailable for reassignment.');
            app(OfficeTaskAssignments::class)->record($work->id, $officeId, $actorId, $reason, $assignee);
        });
    }

    public function certify(int $applicationId, int $officeId, int $actorId, string $note): void
    {
        Validator::make(compact('note'), ['note' => 'required|string|max:255'])->validate();
        DB::transaction(function () use ($applicationId, $officeId, $actorId, $note) {
            $municipality = $this->municipality($applicationId, 'certify_office_work');
            $work = $this->work($applicationId, $officeId, $actorId, $municipality);
            $receipt = DB::table('business_permit_receipts as receipts')
                ->join('business_permit_collections as collections', 'collections.id', '=', 'receipts.collection_id')
                ->join('business_permit_payment_requests as payments', 'payments.id', '=', 'collections.payment_id')
                ->join('business_permit_assessments as assessments', 'assessments.id', '=', 'payments.assessment_id')
                ->where('assessments.application_id', $applicationId)->where('payments.status', 'provider_confirmed')
                ->whereNotNull('collections.receipt_completed_at')->min('receipts.id');
            $this->require($receipt && ! $work->certified_at, 'A recorded receipt and outstanding certification are required.');
            DB::table('permit_office_work')->where('id', $work->id)->update([
                'receipt_id' => $receipt, 'certified_by' => $actorId, 'certification_note' => $note, 'certified_at' => now(),
            ]);
            if (! DB::table('permit_office_work')->where('routing_id', $work->routing_id)->whereNull('certified_at')->exists()) {
                $this->workflow->record($applicationId, 'certify_office_work', 'certified', $work->routing_id);
            }
        });
    }

    private function municipality(int $applicationId, string $action): string
    {
        BusinessPermitApplication::query()->lockForUpdate()->findOrFail($applicationId);
        $this->require($this->workflow->currentAction($applicationId) === $action, 'This office action is unavailable at the current stage.');

        return DB::table('permit_workflow_runs as runs')->join('permit_workflow_definitions as definitions', 'definitions.id', '=', 'runs.definition_id')
            ->where('runs.application_id', $applicationId)->value('definitions.municipality_key');
    }

    private function work(int $applicationId, int $officeId, int $actorId, string $municipality): object
    {
        $work = $this->workForOffice($applicationId, $officeId);
        $assignments = app(OfficeTaskAssignments::class);
        $usesAssignment = $assignments->current($work->id) !== null;
        abort_unless($usesAssignment ? $assignments->mayComplete($work, $actorId) : $this->authority->isActiveMember($municipality, $officeId, $actorId), 403);

        return $work;
    }

    private function workForOffice(int $applicationId, int $officeId): object
    {
        return DB::table('permit_office_work as work')->join('permit_office_routings as routing', 'routing.id', '=', 'work.routing_id')
            ->where('routing.application_id', $applicationId)->where('work.office_id', $officeId)->select('work.*')->firstOrFail();
    }

    private function require(bool $condition, string $message): void
    {
        if (! $condition) {
            throw ValidationException::withMessages(['office' => $message]);
        }
    }
}
