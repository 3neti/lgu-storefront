<?php

namespace App\Http\Controllers\Domain\BusinessPermits;

use App\Domain\BusinessPermits\OfficeTaskAssignments;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Webkul\User\Models\AdminProxy;
use Webkul\User\Models\RoleProxy;

class PermitStaffMaintenanceController
{
    public function offices(Request $request): View
    {
        [$municipality, $municipalities] = $this->browseMunicipality($request);
        $offices = DB::table('permit_offices')->where('municipality_key', $municipality)->orderBy('code')->paginate(25)->withQueryString();

        $delegations = DB::table('permit_office_delegations')->whereIn('office_id', $offices->pluck('id'))->get()->keyBy('office_id');
        $staff = collect();
        if (bouncer()->hasPermission('settings.users.edit')) {
            $admin = AdminProxy::modelClass();
            $staff = $admin::query()->where('status', true)->with('role')->orderBy('name')->get()
                ->filter(fn ($person) => bouncer()->canGrantRole($person->role) && app(OfficeTaskAssignments::class)->canAct($person->id));
        }

        return view('business-permits.office-maintenance', compact('municipality', 'municipalities', 'offices', 'delegations', 'staff'));
    }

    public function createOffice(Request $request): RedirectResponse
    {
        $municipality = $this->municipality($request);
        $data = $request->validate([
            'code' => ['required', 'regex:/\A[a-z][a-z0-9_-]{0,63}\z/', Rule::unique('permit_offices')->where('municipality_key', $municipality)],
            'name' => ['required', 'string', 'max:255'],
        ]);
        DB::table('permit_offices')->insert($data + ['municipality_key' => $municipality, 'active' => true, 'created_at' => now(), 'updated_at' => now()]);

        return $this->officeRedirect($municipality, 'Office created.');
    }

    public function updateOffice(Request $request, int $office): RedirectResponse
    {
        $municipality = $this->municipality($request);
        $data = $request->validate(['name' => ['required', 'string', 'max:255'], 'active' => ['required', 'boolean']]);
        $query = DB::table('permit_offices')->where('municipality_key', $municipality)->where('id', $office);
        abort_unless($query->exists(), 404);
        $query->update($data + ['updated_at' => now()]);

        return $this->officeRedirect($municipality, 'Office updated.');
    }

    public function saveDelegation(Request $request, int $office): RedirectResponse
    {
        $this->requireUserManagement();
        $municipality = $this->municipality($request);
        $data = $request->validate(['admin_id' => 'nullable|integer|min:1', 'reference' => 'required_with:admin_id|nullable|string|max:255']);
        $target = DB::table('permit_offices')->where('municipality_key', $municipality)->find($office);
        abort_unless($target && $target->code === 'engineering', 404);
        if (blank($data['admin_id'] ?? null)) {
            DB::table('permit_office_delegations')->where('office_id', $office)->delete();
        } else {
            $admin = AdminProxy::modelClass();
            $delegate = $admin::query()->with('role')->findOrFail($data['admin_id']);
            abort_unless(bouncer()->canGrantRole($delegate->role) && app(OfficeTaskAssignments::class)->canAct($delegate->id), 403);
            DB::table('permit_office_delegations')->updateOrInsert(['office_id' => $office], [
                'admin_id' => $delegate->id, 'authorized_by' => auth()->guard('admin')->id(),
                'authority_reference' => $data['reference'], 'created_at' => now(),
            ]);
        }

        return $this->officeRedirect($municipality, 'Engineering delegation saved.');
    }

    public function assignments(Request $request): View
    {
        $this->requireUserManagement();
        [$municipality, $municipalities] = $this->browseMunicipality($request);
        $admin = AdminProxy::modelClass();
        $staff = $admin::query()->with('role')->orderBy('name')->paginate(25)->withQueryString();
        $offices = DB::table('permit_offices')->where('municipality_key', $municipality)->orderBy('name')->get();
        $memberships = DB::table('permit_office_memberships')->whereIn('office_id', $offices->pluck('id'))
            ->whereIn('admin_id', $staff->pluck('id'))->where('active', true)->get()->groupBy('admin_id');
        $role = RoleProxy::modelClass();
        $roles = $role::query()->orderBy('name')->get()->filter(fn ($item) => bouncer()->canGrantRole($item));

        $permissionLabels = array_column(config('acl', []), 'name', 'key');

        return view('business-permits.staff-assignments', compact('municipality', 'municipalities', 'staff', 'roles', 'offices', 'memberships', 'permissionLabels'));
    }

    public function assignRole(Request $request, int $staff): RedirectResponse
    {
        $this->requireUserManagement();
        $municipality = $this->municipality($request);
        $data = $request->validate(['role_id' => ['required', 'integer', 'exists:roles,id']]);
        DB::transaction(function () use ($staff, $data) {
            $admin = AdminProxy::modelClass();
            $role = RoleProxy::modelClass();
            $allAccessIds = $role::query()->where('permission_type', 'all')->pluck('id');
            $fullAdmins = $admin::query()->whereIn('role_id', $allAccessIds)->orderBy('id')->lockForUpdate()->get();
            $target = $admin::query()->with('role')->lockForUpdate()->findOrFail($staff);
            $newRole = $role::query()->findOrFail($data['role_id']);
            abort_unless(bouncer()->canGrantRole($target->role) && bouncer()->canGrantRole($newRole), 403);
            if ($target->role_id === $newRole->id) {
                return;
            }
            if ($target->role->permission_type === 'all' && $newRole->permission_type !== 'all'
                && ($fullAdmins->count() === 1 || ($target->status && $fullAdmins->where('status', true)->count() === 1))) {
                throw ValidationException::withMessages(['role_id' => 'Keep at least one active administrator with full access.']);
            }
            Event::dispatch('user.admin.update.before', $target->id);
            $target->update(['role_id' => $newRole->id]);
            Event::dispatch('user.admin.update.after', $target);
        });

        return $this->assignmentRedirect($municipality, 'Bagisto role saved.');
    }

    public function assignOffice(Request $request, int $staff): RedirectResponse
    {
        $this->requireUserManagement();
        $municipality = $this->municipality($request);
        $data = $request->validate(['office_id' => ['required', 'integer', 'min:1'], 'active' => ['required', 'boolean']]);
        DB::transaction(function () use ($staff, $municipality, $data) {
            $admin = AdminProxy::modelClass();
            $target = $admin::query()->with('role')->lockForUpdate()->findOrFail($staff);
            abort_unless(bouncer()->canGrantRole($target->role), 403);
            $office = DB::table('permit_offices')->where('municipality_key', $municipality)->lockForUpdate()->find($data['office_id']);
            abort_unless($office, 404);
            if ($data['active'] && (! $target->status || ! $office->active)) {
                throw ValidationException::withMessages(['office_id' => 'Assign active staff to active offices.']);
            }
            $membership = DB::table('permit_office_memberships')->where('office_id', $office->id)->where('admin_id', $staff);
            if ($membership->exists()) {
                $membership->update(['active' => $data['active'], 'updated_at' => now()]);
            } elseif ($data['active']) {
                DB::table('permit_office_memberships')->insert([
                    'office_id' => $office->id, 'admin_id' => $staff, 'active' => true,
                    'created_at' => now(), 'updated_at' => now(),
                ]);
            }
        });

        return $this->assignmentRedirect($municipality, 'Office membership saved.');
    }

    /** @return array{string, array<string, string>} */
    private function browseMunicipality(Request $request): array
    {
        $municipalities = DB::table('permit_offices')->distinct()->orderBy('municipality_key')->pluck('municipality_key')
            ->mapWithKeys(fn (string $key) => [$key => Str::headline($key)])->all();
        $requested = $this->municipality($request);
        $remembered = $request->session()->get('permit-maintenance.municipality');
        $selected = array_key_exists($requested, $municipalities)
            ? $requested
            : (isset($municipalities[$remembered]) ? $remembered : (count($municipalities) === 1 ? array_key_first($municipalities) : ''));
        if ($selected !== '') {
            $request->session()->put('permit-maintenance.municipality', $selected);
        }

        return [$selected, $municipalities];
    }

    private function municipality(Request $request): string
    {
        $data = $request->validate(['municipality' => [$request->isMethod('GET') ? 'nullable' : 'required', 'regex:/\A[a-z][a-z0-9_-]{0,63}\z/']]);

        return $data['municipality'] ?? '';
    }

    private function requireUserManagement(): void
    {
        abort_unless(bouncer()->hasPermission('settings.users.edit'), 403);
    }

    private function officeRedirect(string $municipality, string $message): RedirectResponse
    {
        return redirect()->route('admin.permit-maintenance.offices', compact('municipality'))->with('status', $message);
    }

    private function assignmentRedirect(string $municipality, string $message): RedirectResponse
    {
        return redirect()->route('admin.permit-maintenance.assignments', compact('municipality'))->with('status', $message);
    }
}
