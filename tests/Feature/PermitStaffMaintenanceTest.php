<?php

use App\Domain\BusinessPermits\OfficeAuthority;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;
use Webkul\User\Models\Admin;
use Webkul\User\Models\Role;

uses(TestCase::class);

test('commissioner explicitly assigns roles and office memberships and can deactivate offices', function () {
    $root = Role::factory()->create(['permission_type' => 'all']);
    $reviewer = Role::factory()->create(['permission_type' => 'custom', 'permissions' => ['business-permits', 'permit-assessments.verify']]);
    $coordinator = Admin::factory()->create(['role_id' => $root->id, 'status' => true]);
    $staff = Admin::factory()->create(['status' => true]);
    $municipality = 'staff-'.Str::lower((string) Str::ulid());
    $this->actingAs($coordinator, 'admin');
    $this->get(route('admin.permit-maintenance.offices'))->assertOk()->assertSee('Permit offices');
    $this->post(route('admin.permit-maintenance.offices.create'), [
        'municipality' => $municipality, 'code' => 'health', 'name' => 'Health Office',
    ])->assertRedirect();
    $office = DB::table('permit_offices')->where('municipality_key', $municipality)->first();
    $this->get(route('admin.permit-maintenance.assignments', compact('municipality')))->assertOk()->assertSee('Role permissions')->assertSee('Verify assessment')->assertSee('permit-assessments.verify');
    $this->put(route('admin.permit-maintenance.assignments.role', $staff->id), [
        'municipality' => $municipality, 'role_id' => $reviewer->id,
    ])->assertRedirect();
    expect($staff->fresh()->role_id)->toBe($reviewer->id);
    $membership = ['municipality' => $municipality, 'office_id' => $office->id, 'active' => 1];
    $this->put(route('admin.permit-maintenance.assignments.office', $staff->id), array_replace($membership, ['municipality' => 'other']))->assertNotFound();
    $url = route('admin.permit-maintenance.assignments.office', $staff->id);
    $this->put($url, $membership)->assertRedirect();
    $authority = app(OfficeAuthority::class);
    expect($authority->isActiveMember($municipality, $office->id, $staff->id))->toBeTrue();
    $this->put($url, array_replace($membership, ['active' => 0]))->assertRedirect();
    expect($authority->isActiveMember($municipality, $office->id, $staff->id))->toBeFalse();
    $this->put($url, $membership)->assertRedirect();
    $this->put(route('admin.permit-maintenance.offices.update', $office->id), [
        'municipality' => $municipality, 'name' => 'Municipal Health', 'active' => 0,
    ])->assertRedirect();
    expect($authority->isActiveMember($municipality, $office->id, $staff->id))->toBeFalse()
        ->and(DB::table('permit_office_memberships')->where('office_id', $office->id)->count())->toBe(1);
});

test('staff administrators cannot grant Bagisto permissions they do not hold', function () {
    $role = Role::factory()->create(['permission_type' => 'custom', 'permissions' => ['permit-maintenance', 'settings.users.edit']]);
    $coordinator = Admin::factory()->create(['role_id' => $role->id, 'status' => true]);
    $staff = Admin::factory()->create(['role_id' => $role->id, 'status' => true]);
    $elevated = Role::factory()->create(['permission_type' => 'all']);
    $this->actingAs($coordinator, 'admin')->put(route('admin.permit-maintenance.assignments.role', $staff->id), [
        'municipality' => 'commissioning-test', 'role_id' => $elevated->id,
    ])->assertForbidden();
    expect($staff->fresh()->role_id)->toBe($role->id);
});
