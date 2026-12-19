<?php

namespace App\Domain\BusinessPermits;

use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class AssessmentWorkflow
{
    public function start(int $applicationId, int $actorId, string $actorName): int
    {
        return DB::transaction(function () use ($applicationId, $actorId, $actorName) {
            $application = BusinessPermitApplication::query()->lockForUpdate()->findOrFail($applicationId);
            if ($application->status !== ApplicationStatus::Reviewed) {
                throw ValidationException::withMessages(['assessment' => 'The application must complete staff review first.']);
            }
            $previous = DB::table('business_permit_assessments')->where('application_id', $applicationId)->where('status', 'superseded')->max('revision');
            if (DB::table('business_permit_assessments')->where('application_id', $applicationId)->where('status', '!=', 'superseded')->exists()) {
                throw ValidationException::withMessages(['assessment' => 'An assessment already exists for this application.']);
            }
            $action = app(StaffWorkflowExecution::class)->currentAction($applicationId);
            if ($action !== null && $action !== 'prepare_assessment') {
                throw ValidationException::withMessages(['assessment' => 'Complete the previous workflow tasks before starting assessment.']);
            }
            $id = DB::table('business_permit_assessments')->insertGetId([
                'application_id' => $applicationId, 'revision' => (int) $previous + 1, 'status' => 'draft', 'currency' => 'PHP', 'prepared_by' => $actorId,
                'created_at' => now(), 'updated_at' => now(),
            ]);
            $this->record($id, 'started', $actorId, $actorName);

            $orders = DB::table('permit_office_work as work')->join('permit_office_routings as routing', 'routing.id', '=', 'work.routing_id')
                ->where('routing.application_id', $applicationId)->where('work.amount', '>', 0)->select('work.*')->orderBy('work.id')->get();
            foreach ($orders as $order) {
                $this->addLine($id, [
                    'description' => $order->office_name,
                    'amount' => (string) $order->amount,
                    'source_reference' => 'Office order #'.$order->id,
                ], $actorId, $actorName);
            }

            $pin = app(PermitRulePin::class)->find($applicationId);
            foreach ($pin['fixed_business_lines'] ?? $pin['renewal_lines'] ?? [] as $source => $line) {
                $this->addLine($id, [
                    'description' => $line['description'], 'amount' => $line['amount'], 'source_reference' => $source,
                ], $actorId, $actorName);
            }
            if ($pin && $pin['tasks']) {
                foreach ($pin['fees'] as $office => $fee) {
                    if ($fee['outcome'] === 'fixed') {
                        $minor = $fee['minor'];
                        $this->addLine($id, [
                            'description' => isset($pin['building']) ? $application->fee_name.' fee' : ucfirst($office).' commissioned fee',
                            'amount' => sprintf('%d.%02d', intdiv($minor, 100), $minor % 100),
                            'source_reference' => 'Commissioned rule #'.$pin['revision_id'].' / '.$office,
                        ], $actorId, $actorName);
                    }
                }
            }

            return $id;
        });
    }

    public function addLine(int $assessmentId, array $data, int $actorId, string $actorName): void
    {
        $validated = Validator::make($data, [
            'description' => ['required', 'string', 'max:255'],
            'amount' => ['required', 'string', 'regex:/\A(?:0|[1-9][0-9]{0,9})(?:\.[0-9]{1,2})?\z/', 'numeric', 'gt:0'],
            'source_reference' => ['required', 'string', 'max:255'],
        ])->validate();

        DB::transaction(function () use ($assessmentId, $validated, $actorId, $actorName) {
            $assessment = $this->lockDraft($assessmentId);
            if (DB::table('business_permit_assessment_lines')->where('assessment_id', $assessment->id)->count() >= 100) {
                throw ValidationException::withMessages(['assessment' => 'An assessment may contain at most 100 lines.']);
            }
            $lineId = DB::table('business_permit_assessment_lines')->insertGetId($validated + ['assessment_id' => $assessmentId, 'added_by' => $actorId, 'created_at' => now()]);
            $this->record($assessmentId, 'line_added', $actorId, $actorName, $lineId);
        });
    }

    public function assignReceiptGroup(int $assessmentId, int $lineId, ?string $group, int $actorId, string $actorName): void
    {
        Validator::make(['receipt_group' => $group], ['receipt_group' => ['nullable', 'string', 'max:48', ReceiptGroups::RULE]])->validate();

        if (in_array($group, [RenewalTreasuryAdjustments::RECEIPT_GROUP, RenewalTreasuryAdjustments::BUILDING_RECEIPT_GROUP, RenewalTreasuryAdjustments::EXCAVATION_RECEIPT_GROUP, RenewalTreasuryAdjustments::DEMOLITION_RECEIPT_GROUP], true)) {
            throw ValidationException::withMessages(['receipt_group' => 'This group is reserved for supplemental renewal receipts.']);
        }

        DB::transaction(function () use ($assessmentId, $lineId, $group, $actorId, $actorName) {
            $this->lockDraft($assessmentId);
            $line = DB::table('business_permit_assessment_lines')->where('assessment_id', $assessmentId)
                ->where('id', $lineId)->whereNull('voided_at')->first();
            if (! $line) {
                throw ValidationException::withMessages(['receipt_group' => 'Select an active line in this draft assessment.']);
            }
            $group = $group === ReceiptGroups::GENERAL ? null : $group;
            if ($line->receipt_group !== $group) {
                DB::table('business_permit_assessment_lines')->where('id', $lineId)->update(['receipt_group' => $group]);
                $this->record($assessmentId, 'receipt_group_assigned', $actorId, $actorName, $lineId);
            }
        });
    }

    public function voidLine(int $assessmentId, int $lineId, int $actorId, string $actorName): void
    {
        DB::transaction(function () use ($assessmentId, $lineId, $actorId, $actorName) {
            $this->lockDraft($assessmentId);
            $updated = DB::table('business_permit_assessment_lines')->where('assessment_id', $assessmentId)->where('id', $lineId)->where('source_reference', 'not like', 'Office order #%')->whereNull('voided_at')->update(['voided_at' => now(), 'voided_by' => $actorId]);
            if (! $updated) {
                throw ValidationException::withMessages(['assessment' => 'The assessment line is unavailable.']);
            }
            $this->record($assessmentId, 'line_voided', $actorId, $actorName, $lineId);
        });
    }

    public function submit(int $assessmentId, int $actorId, string $actorName): void
    {
        DB::transaction(function () use ($assessmentId, $actorId, $actorName) {
            $assessment = $this->lockDraft($assessmentId);
            $lines = DB::table('business_permit_assessment_lines')->where('assessment_id', $assessment->id)->whereNull('voided_at');
            if (! $lines->exists()) {
                throw ValidationException::withMessages(['assessment' => 'Add at least one line before submitting for verification.']);
            }
            $total = BigDecimal::zero();
            foreach ($lines->pluck('amount') as $amount) {
                $total = $total->plus(BigDecimal::of($amount)->toScale(2));
            }
            $total = (string) $total->toScale(2);
            $pin = app(PermitRulePin::class)->find((int) $assessment->application_id);
            $pinnedLines = $pin['fixed_business_lines'] ?? $pin['renewal_lines'] ?? null;
            if ($pinnedLines !== null) {
                $expected = array_map(fn ($line) => [$line['description'], $line['amount']], $pinnedLines);
                $active = $lines->get();
                $actual = $active->mapWithKeys(fn ($line) => [$line->source_reference => [$line->description, $line->amount]])->all();
                if ($actual != $expected || $active->count() !== count($expected)) {
                    throw ValidationException::withMessages(['assessment' => 'The assessment must match the pinned business fee lines.']);
                }
            }
            if ($pin && $pin['tasks']) {
                $expected = [];
                foreach ($pin['fees'] as $office => $fee) {
                    if ($fee['outcome'] === 'fixed') {
                        $minor = $fee['minor'];
                        $expected['Commissioned rule #'.$pin['revision_id'].' / '.$office] = sprintf('%d.%02d', intdiv($minor, 100), $minor % 100);
                    }
                }
                $actual = $lines->pluck('amount', 'source_reference')->map(fn ($amount) => (string) BigDecimal::of($amount)->toScale(2))->all();
                ksort($expected);
                ksort($actual);
                if ($actual !== $expected || $lines->count() !== count($expected)) {
                    throw ValidationException::withMessages(['assessment' => 'This pilot assessment must match the pinned fee lines.']);
                }
            }
            $snapshot = $this->snapshot($assessment, $total);
            DB::table('business_permit_assessments')->where('id', $assessmentId)->update([
                'status' => 'submitted', 'submitted_total' => $total, 'submitted_by' => $actorId, 'submitted_at' => now(), 'snapshot_data' => $snapshot, 'snapshot_hash' => hash('sha256', $snapshot), 'updated_at' => now(),
            ]);
            $this->record($assessmentId, 'submitted', $actorId, $actorName);
            app(StaffWorkflowExecution::class)->record((int) $assessment->application_id, 'prepare_assessment', 'submitted', $assessmentId);
        });
    }

    public function verify(int $assessmentId, int $actorId, string $actorName): void
    {
        DB::transaction(function () use ($assessmentId, $actorId, $actorName) {
            $assessment = $this->lockForDecision($assessmentId, 'submitted');
            if ($actorId === PermitSystemActor::ID) {
                app(PermitSystemActor::class)->requireFixedAssessment($assessment);
            } else {
                $this->requireIndependentActor($assessment, $actorId);
            }
            $this->checkSnapshot($assessment);
            DB::table('business_permit_assessments')->where('id', $assessmentId)->update([
                'status' => 'verified', 'verified_by' => $actorId, 'verified_at' => now(), 'verified_hash' => $assessment->snapshot_hash, 'updated_at' => now(),
            ]);
            $this->record($assessmentId, 'verified', $actorId, $actorName);
            app(StaffWorkflowExecution::class)->record((int) $assessment->application_id, 'verify_assessment', 'verified', $assessmentId);
        });
    }

    public function approve(int $assessmentId, int $actorId, string $actorName): void
    {
        DB::transaction(function () use ($assessmentId, $actorId, $actorName) {
            $assessment = $this->lockForDecision($assessmentId, 'verified');
            if ($actorId === PermitSystemActor::ID) {
                app(PermitSystemActor::class)->requireFixedAssessment($assessment);
            } else {
                $this->requireIndependentActor($assessment, $actorId);
            }
            $expectedVerifier = $actorId === PermitSystemActor::ID
                ? $assessment->verified_by !== null && (int) $assessment->verified_by === PermitSystemActor::ID
                : $assessment->verified_by && (int) $assessment->verified_by !== $actorId;
            if (! $expectedVerifier || ! $assessment->verified_hash || ! hash_equals($assessment->snapshot_hash ?? '', $assessment->verified_hash)) {
                throw ValidationException::withMessages(['assessment' => 'Approval requires a different approver and a valid verification of this snapshot.']);
            }
            $this->checkSnapshot($assessment);
            DB::table('business_permit_assessments')->where('id', $assessmentId)->update([
                'status' => 'approved', 'approved_by' => $actorId, 'approved_at' => now(), 'approved_hash' => $assessment->snapshot_hash, 'updated_at' => now(),
            ]);
            $this->record($assessmentId, 'approved', $actorId, $actorName);
            app(StaffWorkflowExecution::class)->record((int) $assessment->application_id, 'approve_assessment', 'approved', $assessmentId);
        });
    }

    public function assertApprovedSnapshot(object $assessment): void
    {
        $system = $assessment->approved_by !== null && (int) $assessment->approved_by === PermitSystemActor::ID;
        $validActors = $system
            ? $assessment->verified_by !== null && (int) $assessment->verified_by === PermitSystemActor::ID
            : $assessment->approved_by && $assessment->verified_by && (int) $assessment->approved_by !== (int) $assessment->verified_by;
        if ($assessment->status !== 'approved' || ! $validActors || ! $assessment->approved_hash
            || ! $assessment->verified_hash
            || ! hash_equals($assessment->approved_hash, $assessment->snapshot_hash ?? '')
            || ! hash_equals($assessment->verified_hash, $assessment->snapshot_hash ?? '')) {
            throw ValidationException::withMessages(['payment' => 'Payment requires an approved, verified assessment.']);
        }
        if ($system) {
            app(PermitSystemActor::class)->requireFixedAssessment($assessment);
        }
        $this->checkSnapshot($assessment);
    }

    private function lockForDecision(int $assessmentId, string $status): object
    {
        $assessment = DB::table('business_permit_assessments')->where('id', $assessmentId)->lockForUpdate()->first();
        abort_unless($assessment, 404);
        if ($assessment->status !== $status) {
            throw ValidationException::withMessages(['assessment' => 'This action is not available for the current assessment status.']);
        }

        return $assessment;
    }

    private function requireIndependentActor(object $assessment, int $actorId): void
    {
        $participated = (int) $assessment->prepared_by === $actorId || (int) $assessment->submitted_by === $actorId
            || DB::table('business_permit_assessment_lines')->where('assessment_id', $assessment->id)->where(function ($query) use ($actorId) {
                $query->where('added_by', $actorId)->orWhere('voided_by', $actorId);
            })->exists();
        if ($participated) {
            throw ValidationException::withMessages(['assessment' => 'The verifier and approver must not have prepared or submitted this assessment.']);
        }
    }

    private function checkSnapshot(object $assessment): void
    {
        if (! $assessment->snapshot_data || ! $assessment->snapshot_hash || ! $assessment->submitted_total
            || ! hash_equals($assessment->snapshot_hash, hash('sha256', $assessment->snapshot_data))
            || ! hash_equals($assessment->snapshot_hash, hash('sha256', $this->snapshot($assessment, $assessment->submitted_total)))) {
            throw ValidationException::withMessages(['assessment' => 'The assessment snapshot is missing or has changed; it cannot be verified or approved.']);
        }
    }

    private function snapshot(object $assessment, string $total): string
    {
        $application = DB::table('business_permit_applications')->where('id', $assessment->application_id)->first();
        abort_unless($application, 404);
        $lines = DB::table('business_permit_assessment_lines')->where('assessment_id', $assessment->id)->whereNull('voided_at')->orderBy('id')->get();
        $data = [
            'format' => 'assessment_snapshot_v1', 'assessment_id' => (string) $assessment->id, 'application_id' => (string) $application->id,
            'business_name' => $application->business_name, 'owner_name' => $application->owner_name, 'business_address' => $application->business_address,
            'nature_of_business' => $application->nature_of_business, 'contact_number' => $application->contact_number,
            'fee_sku' => $application->fee_sku, 'fee_name' => $application->fee_name,
            'currency' => $assessment->currency, 'total' => (string) BigDecimal::of($total)->toScale(2),
            'lines' => $lines->map(fn ($line) => [
                'id' => (string) $line->id, 'description' => $line->description, 'amount' => (string) BigDecimal::of($line->amount)->toScale(2),
                'source_reference' => $line->source_reference, 'added_by' => (string) $line->added_by,
            ] + ($line->receipt_group === null ? [] : ['receipt_group' => $line->receipt_group]))->all(),
        ];

        $pin = app(PermitRulePin::class)->find((int) $application->id);
        if (isset($pin['fixed_business_lines'])) {
            $data['fixed_business_fees'] = [
                'revision_id' => $pin['revision_id'], 'businesses' => $pin['businesses'], 'business_labels' => $pin['business_labels'], 'lines' => $pin['fixed_business_lines'],
            ];
            if (isset($pin['measured_fee_evidence'])) {
                $data['fixed_business_fees']['measured_fee_evidence'] = $pin['measured_fee_evidence'];
            }
        }
        if (isset($pin['building'])) {
            $data['building'] = $pin['building'] + ['revision_id' => $pin['revision_id']];
            if (DB::table('permit_building_document_corrections')->where('application_id', $application->id)
                ->whereNotNull('resubmitted_at')->exists()) {
                foreach (array_keys($pin['building']['document_hashes']) as $kind) {
                    $data['building']['reviewed_document_hashes'][$kind] = hash('sha256', BuildingPermits::forSku($application->fee_sku)->document($application->id, $kind));
                }
            }
        }
        if (isset($pin['renewal'])) {
            $data['renewal'] = $pin['renewal'] + ['revision_id' => $pin['revision_id']];
        }
        if ($correction = $pin['correction'] ?? null) {
            $data['fee_sku'] = $correction->corrected_sku;
            $data['fee_name'] = $correction->corrected_name;
            $data['classification_correction'] = [
                'id' => (string) $correction->id, 'revision_id' => (string) $correction->revision_id,
                'declared_sku' => $application->fee_sku, 'premises_altered' => $pin['premises_altered'],
                'reason' => $correction->reason, 'actor_id' => (string) $correction->actor_id,
                'effective_hash' => $correction->effective_hash,
            ];
        }

        return json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    private function lockDraft(int $assessmentId): object
    {
        $assessment = DB::table('business_permit_assessments')->where('id', $assessmentId)->lockForUpdate()->first();
        abort_unless($assessment, 404);
        if ($assessment->status !== 'draft') {
            throw ValidationException::withMessages(['assessment' => 'The submitted assessment is locked.']);
        }

        return $assessment;
    }

    private function record(int $assessmentId, string $action, int $actorId, string $actorName, ?int $lineId = null): void
    {
        DB::table('business_permit_assessment_events')->insert([
            'assessment_id' => $assessmentId, 'action' => $action, 'line_id' => $lineId, 'actor_id' => $actorId, 'actor_name' => $actorName, 'created_at' => now(),
        ]);
    }
}
