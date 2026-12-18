<?php

namespace App\Domain\BusinessPermits;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class StaffWorkflowExecution
{
    public function __construct(private ConfigurableWorkflowDefinition $definitions, private StaffWorkflowEvidenceValidator $evidence) {}

    public function start(int $applicationId, int $definitionId): void
    {
        DB::transaction(function () use ($applicationId, $definitionId) {
            $application = BusinessPermitApplication::query()->lockForUpdate()->findOrFail($applicationId);
            $this->require($application->status === ApplicationStatus::Draft);
            $record = DB::table('permit_workflow_definitions')->find($definitionId);
            $this->require($record && $record->published_at);
            $this->definitions->validatePinned($record->definition, $record->definition_hash);
            $definition = $this->evidence->validate($record->definition);
            DB::table('permit_workflow_runs')->insert([
                'application_id' => $applicationId, 'definition_id' => $definitionId,
                'definition_hash' => $record->definition_hash, 'step' => $definition['start'], 'sequence' => 1,
            ]);
            $this->open($applicationId, 1, $definition['start'], $definition['steps'][$definition['start']]);
        });
    }

    /**
     * Internal integration point. Call inside the transaction that writes the referenced
     * domain record, after its authorization and evidence checks have succeeded.
     */
    public function record(int $applicationId, string $action, string $outcome, int $evidenceId): void
    {
        $run = DB::table('permit_workflow_runs')->where('application_id', $applicationId)->lockForUpdate()->first();
        if (! $run) {
            return;
        }

        $record = DB::table('permit_workflow_definitions')->find($run->definition_id);
        $this->require($record && $record->published_at && ! $run->completed_at);
        $definition = $this->definitions->validatePinned($record->definition, $run->definition_hash);
        $step = $definition['steps'][$run->step] ?? null;
        $this->require($step && $step['action'] === $action && isset($step['transitions'][$outcome]));
        $this->advance($run, $definition, $step['transitions'][$outcome], $outcome, $evidenceId);
    }

    /** Apply a guarded transition in the transaction that writes its evidence. Legacy versions have no guarded transitions. */
    public function recordGuarded(int $applicationId, string $outcome, int $evidenceId): bool
    {
        $run = DB::table('permit_workflow_runs')->where('application_id', $applicationId)->lockForUpdate()->first();
        if (! $run) {
            return false;
        }
        $record = DB::table('permit_workflow_definitions')->find($run->definition_id);
        $this->require($record && $record->published_at);
        $definition = $this->definitions->validatePinned($record->definition, $run->definition_hash);
        if (array_column($definition['steps'], 'guarded_transitions') === []) {
            return false;
        }
        $transition = $definition['steps'][$run->step]['guarded_transitions'][$outcome] ?? null;
        $this->require(! $run->completed_at && $transition && $this->guardSatisfied($transition['guard'], $applicationId, $evidenceId));
        $this->advance($run, $definition, $transition['target'], $outcome, $evidenceId);

        return true;
    }

    private function guardSatisfied(string $guard, int $applicationId, int $id): bool
    {
        if (in_array($guard, ['open_document_request', 'replacement_pdf_saved', 'approval_superseded_safely'], true)) {
            $correction = DB::table('permit_building_document_corrections')->where('application_id', $applicationId)->find($id);
            if (! $correction) {
                return false;
            }

            return match ($guard) {
                'open_document_request' => ! $correction->resubmitted_at && ! $correction->superseded_assessment_id,
                'replacement_pdf_saved' => $correction->resubmitted_at && $correction->replacement_hash,
                'approval_superseded_safely' => ! $correction->resubmitted_at && $correction->superseded_assessment_id
                    && DB::table('business_permit_assessments')->where('application_id', $applicationId)
                        ->where('id', $correction->superseded_assessment_id)->where('status', 'superseded')->exists()
                    && ! DB::table('business_permit_payment_requests')->where('assessment_id', $correction->superseded_assessment_id)
                        ->where('status', '!=', 'superseded')->exists(),
            };
        }
        if (in_array($guard, ['issued_payment_on_hold', 'provider_closed_unpaid'], true)) {
            $payment = DB::table('business_permit_payment_requests as payment')
                ->join('business_permit_assessments as assessment', 'assessment.id', '=', 'payment.assessment_id')
                ->where('assessment.application_id', $applicationId)->where('assessment.status', 'approved')
                ->where('payment.id', $id)->first(['payment.*']);
            if (! $payment || ! $payment->attempt_reference || ! $payment->renewal_correction_started_at || $payment->qr_image !== null) {
                return false;
            }

            return $guard === 'issued_payment_on_hold'
                ? in_array($payment->status, ['awaiting_payment', 'review_required'], true)
                : $payment->status === 'closed_unpaid' && PaymentWorkflow::canReturnForCorrection($payment);
        }
        $adjustment = DB::table('permit_renewal_treasury_adjustments')->where('application_id', $applicationId)->find($id);

        return $adjustment && match ($guard) {
            'unreconciled_treasury_correction' => in_array($adjustment->status, ['supplement_due', 'treasury_review'], true),
            'reconciled_treasury_correction' => $adjustment->status === 'reconciled',
            default => false,
        };
    }

    public function returnRenewalFromPayment(int $applicationId, int $evidenceId): void
    {
        $run = DB::table('permit_workflow_runs')->where('application_id', $applicationId)->lockForUpdate()->first();
        $this->require($run && ! $run->completed_at);
        $record = DB::table('permit_workflow_definitions')->find($run->definition_id);
        $this->require($record && $record->published_at);
        $definition = $this->definitions->validatePinned($record->definition, $run->definition_hash);
        $amend = $definition['steps'][$definition['start']]['transitions']['changes_requested'] ?? null;
        $this->require($definition['steps'][$run->step]['action'] === 'collect_payment'
            && ($definition['steps'][$amend]['action'] ?? null) === 'amend_application');
        $this->advance($run, $definition, $amend, 'superseded_for_correction', $evidenceId);
    }

    public function returnProjectFromPayment(int $applicationId, int $correctionId): void
    {
        if ($this->recordGuarded($applicationId, 'superseded_for_document_correction', $correctionId)) {
            return;
        }
        $run = DB::table('permit_workflow_runs')->where('application_id', $applicationId)->lockForUpdate()->first();
        $this->require($run && ! $run->completed_at);
        $record = DB::table('permit_workflow_definitions')->find($run->definition_id);
        $this->require($record && $record->published_at);
        $definition = $this->definitions->validatePinned($record->definition, $run->definition_hash);
        $engineering = $this->definitions->engineeringStep($definition);
        $this->require($definition['steps'][$run->step]['action'] === 'collect_payment'
            && ($definition['steps'][$engineering]['action'] ?? null) === 'collect_office_orders');
        $this->advance($run, $definition, $engineering, 'superseded_for_document_correction', $correctionId);
    }

    private function advance(object $run, array $definition, string $target, string $outcome, int $evidenceId): void
    {
        $applicationId = $run->application_id;
        $next = $definition['steps'][$target];
        $updated = DB::table('permit_workflow_tasks')->where('application_id', $applicationId)
            ->where('sequence', $run->sequence)->where('step', $run->step)->whereNull('completed_at')
            ->update(['outcome' => $outcome, 'evidence_id' => $evidenceId, 'completed_at' => now()]);
        $this->require($updated === 1);
        $complete = $next['action'] === 'complete';
        DB::table('permit_workflow_runs')->where('application_id', $applicationId)->update([
            'step' => $target, 'sequence' => $run->sequence + (int) ! $complete,
            'completed_at' => $complete ? now() : null,
        ]);
        if (! $complete) {
            $this->open($applicationId, $run->sequence + 1, $target, $next);
        }
    }

    /** @param array<string, mixed> $step */
    private function open(int $applicationId, int $sequence, string $id, array $step): void
    {
        DB::table('permit_workflow_tasks')->insert([
            'application_id' => $applicationId, 'sequence' => $sequence, 'step' => $id,
            'assignment' => $step['assigned_to'], 'opened_at' => now(),
        ]);
    }

    public function currentAction(int $applicationId): ?string
    {
        $run = DB::table('permit_workflow_runs')->where('application_id', $applicationId)->lockForUpdate()->first();
        if (! $run) {
            return null;
        }

        $record = DB::table('permit_workflow_definitions')->find($run->definition_id);
        $this->require($record && $record->published_at);
        $definition = $this->definitions->validatePinned($record->definition, $run->definition_hash);

        return $definition['steps'][$run->step]['action'];
    }

    private function require(bool $condition): void
    {
        if (! $condition) {
            throw ValidationException::withMessages(['workflow' => 'This action is unavailable for the pinned workflow.']);
        }
    }
}
