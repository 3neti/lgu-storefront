<?php

namespace App\Domain\BusinessPermits;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class BuildingDocumentCorrections
{
    public function __construct(private BuildingPermits $building, private StaffWorkflowExecution $engine) {}

    public function history(int $application): Collection
    {
        return DB::table('permit_building_document_corrections')->where('application_id', $application)->orderBy('id')->get([
            'id', 'kind', 'reason', 'requested_by_name', 'requested_at', 'resubmitted_at', 'replacement_hash',
            'superseded_assessment_id', 'reviewed_at', 'review_reference',
        ]);
    }

    public function pending(int $application): ?object
    {
        return DB::table('permit_building_document_corrections')->where('application_id', $application)
            ->whereNull('resubmitted_at')->first(['id', 'kind', 'reason']);
    }

    public function request(int $application, int $actor, string $actorName, string $kind, string $reason): void
    {
        abort_unless($this->building->developmentEnabled() && isset(BuildingPermits::DOCUMENTS[$kind]), 404);
        DB::transaction(function () use ($application, $actor, $actorName, $kind, $reason) {
            $this->openReview($application);
            $work = $this->engineeringWork($application, $actor);
            $this->require(! $this->pending($application) && (! $work->ordered_at || $this->awaitingRereview($application, $work->id)),
                'Resolve the open document correction before requesting another.');
            $this->recordRequest($application, $work->id, $actor, $actorName, $kind, $reason);
        });
    }

    public function requestAfterApproval(int $assessmentId, int $actor, string $actorName, string $kind, string $reason): void
    {
        abort_unless($this->building->developmentEnabled() && isset(BuildingPermits::DOCUMENTS[$kind]), 404);
        $paymentLock = null;
        try {
            DB::transaction(function () use ($assessmentId, $actor, $actorName, $kind, $reason, &$paymentLock) {
                $applicationId = DB::table('business_permit_assessments')->where('id', $assessmentId)->value('application_id');
                $application = BusinessPermitApplication::query()->where('fee_sku', BuildingPermits::SKU)->lockForUpdate()->findOrFail($applicationId);
                $assessment = DB::table('business_permit_assessments')->lockForUpdate()->find($assessmentId);
                $work = $this->engineeringWork($application->id, $actor);
                app(AssessmentWorkflow::class)->assertApprovedSnapshot($assessment);
                $this->require($work->ordered_at !== null && ! $this->pending($application->id), 'Engineering review must be complete before returning an approved assessment.');
                $payment = DB::table('business_permit_payment_requests')->where('assessment_id', $assessmentId)->lockForUpdate()->first();
                if ($payment) {
                    $lock = Cache::lock('permit-payment:'.$payment->id, 120);
                    $this->require($lock->get(), 'Payment is being processed. Retry after it finishes.');
                    $paymentLock = $lock;
                    $this->require($payment->status === 'ready' && ! $payment->pay_code && ! $payment->attempt_reference,
                        'Building Permit corrections after approval require an unused checkout. QR Ph has already been issued or payment is under review.');
                    app(PermitOrderWorkflow::class)->cancelUnpaidCheckout($assessment, $payment);
                }
                $correction = $this->recordRequest($application->id, $work->id, $actor, $actorName, $kind, $reason, $assessmentId);
                DB::table('business_permit_assessments')->where('id', $assessmentId)->update(['status' => 'superseded', 'updated_at' => now()]);
                $this->engine->returnBuildingFromPayment($application->id, $correction);
            });
        } finally {
            $paymentLock?->release();
        }
    }

    public function awaitingRereview(int $application, int $work): bool
    {
        return DB::table('permit_building_document_corrections')->where('application_id', $application)->where('work_id', $work)
            ->whereNotNull('superseded_assessment_id')->whereNull('reviewed_at')->exists();
    }

    public function completeRereview(int $application, int $work, int $actor, string $reference): void
    {
        $rows = DB::table('permit_building_document_corrections')->where('application_id', $application)
            ->where('work_id', $work)->whereNull('reviewed_at')->whereNotNull('resubmitted_at');
        $correction = (clone $rows)->whereNotNull('superseded_assessment_id')->latest('id')->value('id');
        $this->require($correction !== null, 'Engineering re-review requires a resubmitted correction.');
        $rows->where('id', '>=', $correction)->update(['reviewed_by' => $actor, 'review_reference' => $reference, 'reviewed_at' => now()]);
        $this->engine->record($application, 'collect_office_orders', 'completed', $correction);
    }

    private function engineeringWork(int $application, int $actor): object
    {
        $work = DB::table('permit_office_work as work')
            ->join('permit_office_routings as routing', 'routing.id', '=', 'work.routing_id')
            ->join('permit_offices as offices', 'offices.id', '=', 'work.office_id')
            ->where('routing.application_id', $application)->where('offices.code', 'engineering')
            ->firstOrFail(['work.*']);
        abort_unless(app(OfficeTaskAssignments::class)->mayComplete($work, $actor), 403);

        return $work;
    }

    private function recordRequest(int $application, int $work, int $actor, string $actorName, string $kind, string $reason, ?int $assessment = null): int
    {
        $this->require(trim($reason) !== '' && mb_strlen($reason) <= 2000, 'Explain why the document must be replaced.');

        return DB::table('permit_building_document_corrections')->insertGetId([
            'application_id' => $application, 'work_id' => $work, 'kind' => $kind,
            'previous_hash' => hash('sha256', $this->building->document($application, $kind)),
            'reason' => trim($reason), 'requested_by' => $actor, 'requested_by_name' => $actorName,
            'requested_at' => now(), 'superseded_assessment_id' => $assessment,
        ]);
    }

    public function replace(int $application, int $customer, int $correction, string $bytes): void
    {
        abort_unless($this->building->developmentEnabled(), 404);
        DB::transaction(function () use ($application, $customer, $correction, $bytes) {
            $this->openReview($application, $customer);
            $request = $this->pending($application);
            $this->require($request && (int) $request->id === $correction, 'This document correction has already been handled or is no longer open.');
            $this->building->validateDocument($request->kind, $bytes);
            $hash = hash('sha256', $bytes);
            $this->require(! hash_equals(hash('sha256', $this->building->document($application, $request->kind)), $hash),
                'Upload a revised document for this correction.');
            DB::table('permit_building_document_corrections')->where('id', $correction)->update([
                'replacement_pdf_base64' => base64_encode($bytes), 'replacement_hash' => $hash, 'resubmitted_at' => now(),
            ]);
        });
    }

    public function requireComplete(int $application): void
    {
        $this->require(! $this->pending($application), 'Wait for the applicant to resubmit the requested document.');
    }

    private function openReview(int $application, ?int $customer = null): void
    {
        $permit = BusinessPermitApplication::query()->where('fee_sku', BuildingPermits::SKU)
            ->when($customer !== null, fn ($query) => $query->where('customer_id', $customer))
            ->lockForUpdate()->findOrFail($application);
        $this->require($permit->status === ApplicationStatus::Reviewed
            && $this->engine->currentAction($application) === 'collect_office_orders'
            && ! DB::table('business_permit_assessments')->where('application_id', $application)->where('status', '!=', 'superseded')->exists(),
            'Document corrections are available during Engineering review before the next assessment.');
    }

    private function require(bool $valid, string $message): void
    {
        if (! $valid) {
            throw ValidationException::withMessages(['building' => $message]);
        }
    }
}
