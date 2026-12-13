<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;
use Webkul\User\Models\Admin;
use Webkul\User\Models\Role;

uses(TestCase::class);

test('starter import previews without writes and preserves edits on rerun without assigning staff', function () {
    $role = Role::factory()->create(['permission_type' => 'all']);
    $admin = Admin::factory()->create(['role_id' => $role->id]);
    $municipality = 'starter-'.Str::lower((string) Str::ulid());
    $offices = DB::table('permit_offices')->where('municipality_key', $municipality);
    $templates = DB::table('permit_starter_roles')->where('municipality_key', $municipality);
    $this->actingAs($admin, 'admin');
    $this->post(route('admin.permit-starters.import'), ['token' => str_repeat('0', 64)])->assertSessionHasErrors('starter_import');
    $preview = $this->post(route('admin.permit-starters.preview'), ['municipality' => $municipality]);
    $preview->assertOk()->assertSee('Create · Municipal Treasury');
    expect($offices->count())->toBe(0)->and($templates->count())->toBe(0);

    $this->post(route('admin.permit-starters.import'), ['token' => $preview->viewData('token')])->assertRedirect();
    expect($offices->count())->toBe(5)->and($templates->count())->toBe(7);
    $createdRoleId = (clone $templates)->where('template_code', 'verification')->value('role_id');
    Role::query()->whereKey($createdRoleId)->update(['name' => 'Local verifier name']);
    (clone $offices)->where('code', 'treasury')->update(['name' => 'Local Treasury name']);
    $preview = $this->post(route('admin.permit-starters.preview'), ['municipality' => $municipality]);
    $preview->assertOk()->assertSee('Skip · Local Treasury name')->assertSee('Skip · Local verifier name');
    $this->post(route('admin.permit-starters.import'), ['token' => $preview->viewData('token')])->assertRedirect();
    expect($offices->count())->toBe(5)->and($templates->count())->toBe(7)
        ->and(DB::table('permit_office_memberships')->whereIn('office_id', $offices->pluck('id'))->count())->toBe(0)
        ->and(Admin::query()->whereIn('role_id', $templates->pluck('role_id'))->count())->toBe(0);
});

test('commissioners cannot import Bagisto roles unless they can create roles', function () {
    $role = Role::factory()->create(['permission_type' => 'custom', 'permissions' => ['permit-commissioning']]);
    $admin = Admin::factory()->create(['role_id' => $role->id]);
    $this->actingAs($admin, 'admin')->post(route('admin.permit-starters.preview'), ['municipality' => 'starter-test'])->assertForbidden();
});
