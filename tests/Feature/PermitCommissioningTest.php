<?php

use App\Domain\BusinessPermits\PermitCommissioning;
use App\Domain\BusinessPermits\WorkflowDefinitionRepository;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;
use Webkul\User\Models\Admin;
use Webkul\User\Models\Role;

uses(TestCase::class);

test('commissioning requires review, blocks unsupported staffing and publishes explicit SKU overrides', function () {
    $municipality = 'commission-'.Str::lower((string) Str::ulid());
    $role = Role::factory()->create(['permission_type' => 'all']);
    [$admin] = Admin::factory()->count(3)->create(['role_id' => $role->id, 'status' => true])->all();
    $repository = app(WorkflowDefinitionRepository::class);
    $yaml = file_get_contents(app_path('Domain/BusinessPermits/Definitions/staff-permit.v1.yaml'));
    $default = $repository->storeDraft($municipality, $yaml, $admin->id);
    $override = $repository->storeDraft($municipality, str_replace('version: 1', 'version: 2', $yaml), $admin->id);
    $repository->publish($default, $admin->id);
    $repository->publish($override, $admin->id);
    $sku = 'MAYOR-MANUFACTURER-1';
    if (! in_array($sku, app(PermitCommissioning::class)->skus(), true)) {
        DB::table('product_flat')->insert(['sku' => $sku, 'name' => 'Commissioning fixture', 'status' => 1, 'visible_individually' => 1]);
    }

    $this->actingAs($admin, 'admin')->get(route('admin.permit-commissioning.show'))->assertOk()->assertSee('Permit Workflow');
    $this->post(route('admin.permit-commissioning.review'), [
        'default' => ['mode' => 'single_officer', 'definition_id' => $default],
    ])->assertRedirect();
    $commissioning = app(PermitCommissioning::class);
    $staleToken = $commissioning->settings()->review_token;
    $this->get(route('admin.permit-commissioning.guide'))
        ->assertOk()
        ->assertSeeInOrder(['Service catalogue', 'Lines of business', 'Offices and roles', 'Application questions', 'Fee rules', 'Permit template', 'Workflow settings'])
        ->assertSee('After publishing')
        ->assertSee('Single-officer execution is unavailable')
        ->assertDontSee('Activate pilot');
    $this->post(route('admin.permit-commissioning.publish'), ['review_token' => $staleToken])->assertSessionHasErrors('publish');

    $this->post(route('admin.permit-commissioning.review'), [
        'default' => ['mode' => 'multiple_officers', 'definition_id' => $default],
        'overrides' => [$sku => ['mode' => 'multiple_officers', 'definition_id' => $override]],
    ])->assertRedirect();
    $token = $commissioning->settings()->review_token;
    $this->get(route('admin.permit-commissioning.guide'))
        ->assertOk()
        ->assertSee('Multiple officers · staff_permit v1 (#'.$default.')')
        ->assertSee('Multiple officers · staff_permit v2 (#'.$override.')');
    expect($commissioning->settings()->published)->toBeNull();
    $this->post(route('admin.permit-commissioning.publish'), ['review_token' => $staleToken])->assertSessionHasErrors('publish');
    $this->post(route('admin.permit-commissioning.publish'), ['review_token' => $token])->assertRedirect();
    expect($commissioning->selection($sku)['definition_id'])->toBe($override)
        ->and($commissioning->selection('MAYOR-UNLISTED')['definition_id'])->toBe($default);
});
