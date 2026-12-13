<?php

namespace App\Domain\BusinessPermits;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class ApplicationWorkflow
{
    public function submit(int $applicationId, int $customerId, string $actorName): void
    {
        DB::transaction(function () use ($applicationId, $customerId, $actorName) {
            $application = BusinessPermitApplication::query()->lockForUpdate()->findOrFail($applicationId);
            abort_unless($application->customer_id === $customerId, 404);
            $this->requireState($application, [ApplicationStatus::Draft, ApplicationStatus::ChangesRequested]);

            Validator::make($application->only(['business_name', 'owner_name', 'business_address', 'nature_of_business', 'contact_number']), [
                'business_name' => ['required', 'string', 'max:255'],
                'owner_name' => ['required', 'string', 'max:255'],
                'business_address' => ['required', 'string', 'max:255'],
                'nature_of_business' => ['required', 'string', 'max:255'],
                'contact_number' => ['required', 'string', 'max:255'],
            ])->validate();

            $this->record($application, ApplicationStatus::Submitted, 'customer', $customerId, $actorName);
        });
    }

    public function review(int $applicationId, ApplicationStatus $target, int $staffId, string $actorName, ?string $note): void
    {
        DB::transaction(function () use ($applicationId, $target, $staffId, $actorName, $note) {
            $application = BusinessPermitApplication::query()->lockForUpdate()->findOrFail($applicationId);
            $allowed = match ($target) {
                ApplicationStatus::UnderReview => [ApplicationStatus::Submitted],
                ApplicationStatus::ChangesRequested, ApplicationStatus::Reviewed => [ApplicationStatus::UnderReview],
                default => [],
            };
            $this->requireState($application, $allowed);
            if ($target === ApplicationStatus::ChangesRequested && blank($note)) {
                throw ValidationException::withMessages(['note' => 'Explain what the applicant needs to change.']);
            }
            $this->record($application, $target, 'admin', $staffId, $actorName, $note);
        });
    }

    public function saveDraft(int $applicationId, int $customerId, array $data): void
    {
        DB::transaction(function () use ($applicationId, $customerId, $data) {
            $application = BusinessPermitApplication::query()->lockForUpdate()->findOrFail($applicationId);
            abort_unless($application->customer_id === $customerId, 404);
            $this->requireState($application, [ApplicationStatus::Draft, ApplicationStatus::ChangesRequested]);
            $application->update($data);
        });
    }

    private function requireState(BusinessPermitApplication $application, array $allowed): void
    {
        if (! in_array($application->status, $allowed, true)) {
            throw ValidationException::withMessages(['workflow' => 'This action is no longer available for the current application status.']);
        }
    }

    private function record(BusinessPermitApplication $application, ApplicationStatus $target, string $actorType, int $actorId, string $actorName, ?string $note = null): void
    {
        DB::table('business_permit_application_events')->insert([
            'application_id' => $application->id,
            'from_status' => $application->status->value,
            'to_status' => $target->value,
            'actor_type' => $actorType,
            'actor_id' => $actorId,
            'actor_name' => $actorName,
            'note' => $note,
            'created_at' => now(),
        ]);
        $application->status = $target;
        $application->save();
    }
}
