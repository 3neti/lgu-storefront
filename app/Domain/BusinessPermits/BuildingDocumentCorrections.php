<?php

namespace App\Domain\BusinessPermits;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class BuildingDocumentCorrections
{
    public function __construct(private BuildingPermits $building, private StaffWorkflowExecution $engine) {}

    public function history(int $application): Collection
    {
        return DB::table('permit_building_document_corrections')->where('application_id', $application)->orderBy('id')->get([
            'id', 'kind', 'reason', 'requested_by_name', 'requested_at', 'resubmitted_at', 'replacement_hash',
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
            $work = DB::table('permit_office_work as work')
                ->join('permit_office_routings as routing', 'routing.id', '=', 'work.routing_id')
                ->join('permit_offices as offices', 'offices.id', '=', 'work.office_id')
                ->where('routing.application_id', $application)->where('offices.code', 'engineering')
                ->firstOrFail(['work.*']);
            abort_unless(app(OfficeTaskAssignments::class)->mayComplete($work, $actor), 403);
            $this->require(! $work->ordered_at && ! $this->pending($application), 'Resolve the open document correction before requesting another.');
            $this->require(trim($reason) !== '' && mb_strlen($reason) <= 2000, 'Explain why the document must be replaced.');
            DB::table('permit_building_document_corrections')->insert([
                'application_id' => $application, 'work_id' => $work->id, 'kind' => $kind,
                'previous_hash' => hash('sha256', $this->building->document($application, $kind)),
                'reason' => trim($reason), 'requested_by' => $actor, 'requested_by_name' => $actorName,
                'requested_at' => now(),
            ]);
        });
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
            && ! DB::table('business_permit_assessments')->where('application_id', $application)->exists(),
            'Document corrections are available during Engineering review before assessment.');
    }

    private function require(bool $valid, string $message): void
    {
        if (! $valid) {
            throw ValidationException::withMessages(['building' => $message]);
        }
    }
}
