<?php

use Illuminate\Support\Facades\DB;
use Tests\TestCase;
use Webkul\User\Models\Admin;
use Webkul\User\Models\Role;

uses(TestCase::class);

test('commissioning staff can review and publish a YAML version without selecting it for checkout', function () {
    $role = Role::factory()->create(['permission_type' => 'custom', 'permissions' => ['permit-commissioning']]);
    $admin = Admin::factory()->create(['role_id' => $role->id, 'status' => true]);
    $yaml = file_get_contents(app_path('Domain/BusinessPermits/Definitions/office-permit.v1.yaml'));
    $route = 'admin.permit-commissioning.definitions.';
    $activations = DB::table('permit_pilot_activations')->count();

    $this->actingAs($admin, 'admin')->get(route($route.'create', ['template' => 'office']))
        ->assertOk()->assertSee('Save and review draft')->assertSee('workflow: office_permit');
    $this->post(route($route.'store'), ['municipality' => 'workflow-admin-test', 'yaml' => 'steps: ['])
        ->assertSessionHasErrors('yaml');
    $wrongProfile = str_replace('workflow: office_permit', 'workflow: staff_permit', $yaml);
    $this->post(route($route.'store'), ['municipality' => 'workflow-admin-test', 'yaml' => $wrongProfile])
        ->assertSessionHasErrors('yaml');

    $response = $this->post(route($route.'store'), ['municipality' => 'workflow-admin-test', 'yaml' => $yaml]);
    $record = DB::table('permit_workflow_definitions')->where('municipality_key', 'workflow-admin-test')->first();
    $response->assertRedirect(route($route.'show', $record->id));
    expect($record->published_at)->toBeNull();

    $this->post(route($route.'publish', $record->id), ['token' => str_repeat('a', 64)])
        ->assertSessionHasErrors('publish');

    $this->get(route($route.'show', $record->id))->assertOk()
        ->assertSee('Steps and transitions')->assertSee('Validation passed')->assertSee('Publish workflow definition');
    $token = session('permit-definition-review.token');
    $this->post(route($route.'publish', $record->id), compact('token'))
        ->assertRedirect(route($route.'show', $record->id));
    expect(DB::table('permit_workflow_definitions')->find($record->id)->published_at)->not->toBeNull()
        ->and(DB::table('permit_pilot_activations')->count())->toBe($activations);

    $this->get(route($route.'create', ['from' => $record->id]))->assertOk()->assertSee('version: 2');
    $this->post(route($route.'store'), ['municipality' => 'workflow-admin-test', 'yaml' => $yaml])
        ->assertSessionHasErrors('yaml');
});

test('permit reviewers without commissioning access cannot create workflow definitions', function () {
    $role = Role::factory()->create(['permission_type' => 'custom', 'permissions' => ['business-permits']]);
    $admin = Admin::factory()->create(['role_id' => $role->id, 'status' => true]);

    $this->actingAs($admin, 'admin')->post(route('admin.permit-commissioning.definitions.store'), [])->assertStatus(401);
});

test('the Ipil workflow editor previews live transitions without saving or publishing', function () {
    $admin = Admin::factory()->create(['status' => true]);
    $route = 'admin.permit-commissioning.definitions.';
    $yaml = file_get_contents(app_path('Domain/BusinessPermits/Definitions/staff-permit.v2.yaml'));
    $before = DB::table('permit_workflow_definitions')->count();

    $this->actingAs($admin, 'admin')->get(route($route.'create', ['template' => 'ipil-rehearsal']))
        ->assertOk()->assertSee('Workflow flowchart')->assertSee('version: 2')->assertSee('data-schema', false)
        ->assertViewHas('editorSchema', function (array $schema): bool {
            $step = $schema['properties']['steps']['additionalProperties'];
            return in_array('review_application', $step['properties']['action']['enum'], true)
                && in_array('bplo', $step['properties']['assigned_to']['enum'], true)
                && $step['required'] === ['action', 'assigned_to', 'transitions'];
        });
    $this->postJson(route($route.'preview'), ['yaml' => $yaml])->assertOk()
        ->assertJsonPath('workflow.steps.review.transitions.changes_requested', 'amend')
        ->assertJsonPath('workflow.steps.amend.transitions.resubmitted', 'review')
        ->assertJsonPath('error', null);
    $this->postJson(route($route.'preview'), ['yaml' => str_replace('changes_requested: amend', 'changes_requested: missing', $yaml)])
        ->assertUnprocessable()->assertJsonPath('message', 'Invalid workflow transition.');
    $this->postJson(route($route.'preview'), ['yaml' => 'steps: ['])
        ->assertUnprocessable()->assertJsonPath('message', 'Invalid workflow YAML.');
    expect(DB::table('permit_workflow_definitions')->count())->toBe($before);
});
