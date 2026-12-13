<?php

namespace App\Domain\BusinessPermits;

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
            if (DB::table('business_permit_assessments')->where('application_id', $applicationId)->exists()) {
                throw ValidationException::withMessages(['assessment' => 'An assessment already exists for this application.']);
            }
            $id = DB::table('business_permit_assessments')->insertGetId([
                'application_id' => $applicationId, 'status' => 'draft', 'currency' => 'PHP', 'prepared_by' => $actorId,
                'created_at' => now(), 'updated_at' => now(),
            ]);
            $this->record($id, 'started', $actorId, $actorName);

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

    public function voidLine(int $assessmentId, int $lineId, int $actorId, string $actorName): void
    {
        DB::transaction(function () use ($assessmentId, $lineId, $actorId, $actorName) {
            $this->lockDraft($assessmentId);
            $updated = DB::table('business_permit_assessment_lines')->where('assessment_id', $assessmentId)->where('id', $lineId)->whereNull('voided_at')->update(['voided_at' => now(), 'voided_by' => $actorId]);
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
            $total = $lines->selectRaw('SUM(amount) as total')->value('total');
            DB::table('business_permit_assessments')->where('id', $assessmentId)->update([
                'status' => 'submitted', 'submitted_total' => $total, 'submitted_by' => $actorId, 'submitted_at' => now(), 'updated_at' => now(),
            ]);
            $this->record($assessmentId, 'submitted', $actorId, $actorName);
        });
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
