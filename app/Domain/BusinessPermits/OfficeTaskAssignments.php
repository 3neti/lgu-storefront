<?php

namespace App\Domain\BusinessPermits;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Webkul\User\Models\AdminProxy;

class OfficeTaskAssignments
{
    public function eligibleStaff(int $officeId): array
    {
        return DB::table('permit_office_memberships')->where('office_id', $officeId)->where('active', true)->pluck('admin_id')
            ->filter(fn ($id) => $this->canAct((int) $id))->map(fn ($id) => (int) $id)->values()->all();
    }

    public function canAct(int $actorId): bool
    {
        $model = AdminProxy::modelClass();
        $admin = $model::query()->with('role')->where('status', true)->find($actorId);

        return $admin?->role && ($admin->role->permission_type === 'all' || in_array('business-permits', $admin->role->permissions ?? [], true));
    }

    public function current(int $workId): ?object
    {
        return DB::table('permit_office_assignment_events')->where('work_id', $workId)->latest('id')->first();
    }

    public function resolve(int $officeId, ?int $requested = null): array
    {
        $office = DB::table('permit_offices')->find($officeId);
        $staff = $office?->active ? $this->eligibleStaff($officeId) : [];
        if ($requested !== null) {
            if (! in_array($requested, $staff, true)) {
                throw ValidationException::withMessages(['assignee' => 'Choose an eligible member of this office.']);
            }

            return ['kind' => 'officer', 'assignee_id' => $requested];
        }
        if ($staff) {
            return ['kind' => 'office', 'assignee_id' => null];
        }
        $delegate = $office?->active ? DB::table('permit_office_delegations')->where('office_id', $officeId)->first() : null;
        if ($delegate && $this->canAct((int) $delegate->admin_id)) {
            return ['kind' => 'delegate', 'assignee_id' => $delegate->admin_id, 'authority_reference' => $delegate->authority_reference];
        }

        return ['kind' => 'hold', 'assignee_id' => null];
    }

    public function record(int $workId, int $officeId, int $actor, string $reason, ?int $requested = null): void
    {
        DB::table('permit_office_assignment_events')->insert($this->resolve($officeId, $requested) + [
            'work_id' => $workId, 'actor_id' => $actor, 'reason' => $reason, 'created_at' => now(),
        ]);
    }

    public function mayComplete(object $work, int $actorId): bool
    {
        $assignment = $this->current($work->id);
        if (! $assignment || ! $this->canAct($actorId)) {
            return false;
        }
        $office = DB::table('permit_offices')->find($work->office_id);
        if (! $office?->active) {
            return false;
        }
        $staff = $this->eligibleStaff($work->office_id);

        return match ($assignment->kind) {
            'office' => in_array($actorId, $staff, true),
            'officer' => (int) $assignment->assignee_id === $actorId && in_array($actorId, $staff, true),
            'delegate' => (int) $assignment->assignee_id === $actorId && $staff === []
                && DB::table('permit_office_delegations')->where('office_id', $work->office_id)->where('admin_id', $actorId)
                    ->where('authority_reference', $assignment->authority_reference)->exists(),
            default => false,
        };
    }
}
