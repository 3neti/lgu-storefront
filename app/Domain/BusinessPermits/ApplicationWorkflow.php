<?php

namespace App\Domain\BusinessPermits;

use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Webkul\Sales\Repositories\OrderRepository;

class ApplicationWorkflow
{
    public function __construct(private ApplicationWorkflowDefinition $definitions) {}

    public function submit(int $applicationId, int $customerId, string $actorName): void
    {
        DB::transaction(function () use ($applicationId, $customerId, $actorName) {
            $application = BusinessPermitApplication::query()->lockForUpdate()->findOrFail($applicationId);
            abort_unless($application->customer_id === $customerId, 404);
            $target = $this->transition($application, 'submit');

            Validator::make($application->only(['business_name', 'owner_name', 'business_address', 'nature_of_business', 'contact_number']), [
                'business_name' => ['required', 'string', 'max:255'],
                'owner_name' => ['required', 'string', 'max:255'],
                'business_address' => ['required', 'string', 'max:255'],
                'nature_of_business' => ['required', 'string', 'max:255'],
                'contact_number' => ['required', 'string', 'max:255'],
            ])->validate();

            $amending = $application->status === ApplicationStatus::ChangesRequested;
            $selection = $application->status === ApplicationStatus::Draft ? app(PermitCommissioning::class)->selection($application->fee_sku) : null;
            $definitionId = LocalPermitSimulation::staffDefinition($customerId, $application->fee_sku)
                ?? $selection['definition_id'] ?? config('permit-workflow.staff_definition_id');
            if ($application->fee_sku === BuildingPermits::SKU) {
                $pin = app(PermitRulePin::class)->find($applicationId);
                if (! isset($pin['building']['document_hashes'])) {
                    throw ValidationException::withMessages(['building' => 'Submit the required Building Permit documents first.']);
                }
                $definitionId = $pin['definition_id'];
            } elseif ($application->isRenewal()) {
                $pin = app(PermitRulePin::class)->find($applicationId);
                if (! isset($pin['renewal'])) {
                    throw ValidationException::withMessages(['renewal' => 'Review and sign the renewal before submitting.']);
                }
                $definitionId = $pin['definition_id'];
            } elseif ($application->status === ApplicationStatus::Draft) {
                $pin = app(PermitRulePin::class)->pin($application, null);
                if (! isset($pin['fixed_business_lines'])) {
                    $definitionId = $pin['definition_id'] ?? (InstantCheckout::policy($application->fee_sku, $pin['pilot_activation_id'] ?? null)['definition_id'] ?? $definitionId);
                }
            }
            if ($definitionId && $application->status === ApplicationStatus::Draft) {
                app(StaffWorkflowExecution::class)->start($applicationId, (int) $definitionId);
            }
            $eventId = $this->record($application, $target, 'customer', $customerId, $actorName);
            if ($amending) {
                app(StaffWorkflowExecution::class)->record($applicationId, 'amend_application', 'resubmitted', $eventId);
            }
        });
    }

    public function review(int $applicationId, ApplicationStatus $target, int $staffId, string $actorName, ?string $note): void
    {
        DB::transaction(function () use ($applicationId, $target, $staffId, $actorName, $note) {
            $application = BusinessPermitApplication::query()->lockForUpdate()->findOrFail($applicationId);
            $action = match ($target) {
                ApplicationStatus::UnderReview => 'start_review',
                ApplicationStatus::ChangesRequested => 'request_changes',
                ApplicationStatus::Reviewed => 'complete_review',
                default => null,
            };
            if ($action === null) {
                throw ValidationException::withMessages(['workflow' => 'This action is no longer available for the current application status.']);
            }
            $target = $this->transition($application, $action);
            if ($target === ApplicationStatus::ChangesRequested && $application->isRenewal()) {
                throw ValidationException::withMessages(['renewal' => 'Returning a signed renewal for changes is unavailable.']);
            }
            if ($target === ApplicationStatus::ChangesRequested && blank($note)) {
                throw ValidationException::withMessages(['note' => 'Explain what the applicant needs to change.']);
            }
            $actorType = 'admin';
            if ($staffId === PermitSystemActor::ID) {
                app(PermitSystemActor::class)->requireAuthorization($applicationId);
                $actorType = 'system';
            }
            $eventId = $this->record($application, $target, $actorType, $staffId, $actorName, $note);
            if ($target !== ApplicationStatus::UnderReview) {
                app(StaffWorkflowExecution::class)->record($applicationId, 'review_application',
                    $target === ApplicationStatus::Reviewed ? 'approved' : 'changes_requested', $eventId);
                if ($target === ApplicationStatus::Reviewed && ! empty(app(PermitRulePin::class)->find($applicationId)['tasks'])) {
                    app(OfficeCoordination::class)->routePinnedEngineering($applicationId);
                }
            }
        });
    }

    public function requestRenewalCorrection(int $assessmentId, int $staffId, string $staffName, string $reason): int
    {
        $paymentLock = null;
        try {
            return DB::transaction(function () use ($assessmentId, $staffId, $staffName, $reason, &$paymentLock) {
                $applicationId = DB::table('business_permit_assessments')->where('id', $assessmentId)->value('application_id');
                $application = BusinessPermitApplication::query()->lockForUpdate()->findOrFail($applicationId);
                abort_unless($application->isRenewal(), 404);
                $assessment = DB::table('business_permit_assessments')->lockForUpdate()->find($assessmentId);
                app(AssessmentWorkflow::class)->assertApprovedSnapshot($assessment);
                $payment = DB::table('business_permit_payment_requests')->where('assessment_id', $assessmentId)->lockForUpdate()->first();
                if ($payment) {
                    $lock = Cache::lock('permit-payment:'.$payment->id, 120);
                    if (! $lock->get()) {
                        throw ValidationException::withMessages(['correction' => 'Payment is being processed. Retry after it finishes.']);
                    }
                    $paymentLock = $lock;
                    $unused = $payment->status === 'ready' && ! $payment->pay_code && ! $payment->attempt_reference;
                    $closedUnpaid = $payment->status === 'closed_unpaid' && $payment->renewal_correction_started_at
                        && $payment->provider_checked_at && ! $payment->provider_confirmed_at
                        && (int) $payment->provider_target_minor === (int) $payment->amount_minor
                        && $payment->provider_collected_minor !== null && (int) $payment->provider_collected_minor === 0;
                    if (! $unused && ! $closedUnpaid) {
                        throw ValidationException::withMessages(['correction' => 'Treasury must reconcile any issued QR Ph and confirm it is closed unpaid before returning the renewal.']);
                    }
                    $order = app(PermitOrderWorkflow::class)->existing($assessmentId, $assessment->approved_hash);
                    if (! $order || $order->invoices()->exists() || ! app(OrderRepository::class)->cancel($order)) {
                        throw ValidationException::withMessages(['correction' => 'The unpaid order could not be canceled.']);
                    }
                    DB::table('business_permit_payment_requests')->where('id', $payment->id)->update(['status' => 'superseded', 'updated_at' => now()]);
                }

                DB::table('business_permit_assessments')->where('id', $assessmentId)->update(['status' => 'superseded', 'updated_at' => now()]);
                $event = $this->record($application, ApplicationStatus::ChangesRequested, 'admin', $staffId, $staffName, $reason);
                app(StaffWorkflowExecution::class)->returnRenewalFromPayment($application->id, $event);

                return $application->id;
            });
        } finally {
            $paymentLock?->release();
        }
    }

    public function saveDraft(int $applicationId, int $customerId, array $data): void
    {
        DB::transaction(function () use ($applicationId, $customerId, $data) {
            $application = BusinessPermitApplication::query()->lockForUpdate()->findOrFail($applicationId);
            abort_unless($application->customer_id === $customerId, 404);
            if (! $application->isEditable()) {
                throw ValidationException::withMessages(['workflow' => 'This action is no longer available for the current application status.']);
            }
            if ($application->isRenewal()) {
                if (array_key_exists('renewal_receipts_year', $data)) {
                    $application->renewal_receipts_year = $data['renewal_receipts_year'];
                }
                if (array_key_exists('renewal_receipts', $data)) {
                    $amount = $data['renewal_receipts'];
                    $application->renewal_receipts_minor = $this->receiptCentavos($amount);
                }
                if (array_key_exists('renewal_activity_receipts', $data)) {
                    $application->renewal_activity_receipts = array_map($this->receiptCentavos(...), $data['renewal_activity_receipts']);
                }
            }
            $application->update(Arr::except($data, ['renewal_receipts_year', 'renewal_receipts', 'renewal_activity_receipts']));
        });
    }

    private function receiptCentavos(?string $amount): ?int
    {
        if ($amount === null || $amount === '') {
            return null;
        }
        [$pesos, $centavos] = array_pad(explode('.', $amount, 2), 2, '0');

        return (int) $pesos * 100 + (int) str_pad($centavos, 2, '0');
    }

    private function transition(BusinessPermitApplication $application, string $action): ApplicationStatus
    {
        $definition = $this->definitions->load($application->workflow_version, $application->workflow_definition_hash);
        $transition = $definition['transitions'][$action];
        if (! in_array($application->status->value, $transition['from'], true)) {
            throw ValidationException::withMessages(['workflow' => 'This action is no longer available for the current application status.']);
        }

        return ApplicationStatus::from($transition['to']);
    }

    private function record(BusinessPermitApplication $application, ApplicationStatus $target, string $actorType, int $actorId, string $actorName, ?string $note = null): int
    {
        $eventId = DB::table('business_permit_application_events')->insertGetId([
            'application_id' => $application->id,
            'from_status' => $application->status->value,
            'to_status' => $target->value,
            'actor_type' => $actorType,
            'actor_id' => $actorId,
            'actor_name' => $actorName,
            'note' => $note,
            'workflow_version' => $application->workflow_version,
            'workflow_definition_hash' => $application->workflow_definition_hash,
            'created_at' => now(),
        ]);
        $application->status = $target;
        $application->save();

        return $eventId;
    }
}
