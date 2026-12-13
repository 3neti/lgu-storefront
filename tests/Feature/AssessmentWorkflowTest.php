<?php

use App\Domain\BusinessPermits\BusinessPermitApplication;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;
use Webkul\User\Models\Admin;
use Webkul\User\Models\Role;

uses(TestCase::class);

test('assessment follows review and locks an exact snapshot while preserving voided lines', function () {
    $role = Role::factory()->create(['permission_type' => 'custom', 'permissions' => ['permit-assessments']]);
    $staff = Admin::factory()->create(['role_id' => $role->id]);
    $application = BusinessPermitApplication::factory()->create(['status' => 'reviewed']);
    $this->actingAs($staff, 'admin')->get(route('admin.permit-assessments.index'))->assertOk()->assertSee($application->business_name);
    $this->post(route('admin.permit-assessments.start', $application->id))->assertRedirect();
    $assessment = DB::table('business_permit_assessments')->where('application_id', $application->id)->first();
    $this->get(route('admin.permit-assessments.show', $assessment->id))->assertOk()->assertSee('Add a charge');
    $this->post(route('admin.permit-assessments.submit', $assessment->id))->assertSessionHasErrors('assessment');
    $this->post(route('admin.permit-assessments.lines.add', $assessment->id), ['description' => 'Charge A', 'amount' => '100.10', 'source_reference' => 'Schedule A'])->assertRedirect();
    $this->post(route('admin.permit-assessments.lines.add', $assessment->id), ['description' => 'Correction', 'amount' => '9.00', 'source_reference' => 'Schedule A'])->assertRedirect();
    $line = DB::table('business_permit_assessment_lines')->where('assessment_id', $assessment->id)->where('description', 'Correction')->first();
    $this->post(route('admin.permit-assessments.lines.void', [$assessment->id, $line->id]))->assertRedirect();
    $this->post(route('admin.permit-assessments.lines.add', $assessment->id), ['description' => 'Charge B', 'amount' => '200.20', 'source_reference' => 'Schedule B'])->assertRedirect();
    $this->post(route('admin.permit-assessments.submit', $assessment->id))->assertRedirect();
    $assessment = DB::table('business_permit_assessments')->find($assessment->id);
    expect($assessment->status)->toBe('submitted')->and($assessment->submitted_total)->toBe('300.30');
    $this->get(route('admin.permit-assessments.show', $assessment->id))->assertSee('Submitted for verification')->assertSee('300.30')->assertSee('Voided');
    $this->post(route('admin.permit-assessments.lines.add', $assessment->id), ['description' => 'Late', 'amount' => '1.00', 'source_reference' => 'Ref'])->assertSessionHasErrors('assessment');
    $this->post(route('admin.permit-assessments.lines.void', [$assessment->id, $line->id]))->assertSessionHasErrors('assessment');
    $this->post(route('admin.permit-assessments.submit', $assessment->id))->assertSessionHasErrors('assessment');
    expect(DB::table('business_permit_assessment_lines')->where('assessment_id', $assessment->id)->count())->toBe(3);
    expect(DB::table('business_permit_assessment_events')->where('assessment_id', $assessment->id)->orderBy('id')->pluck('action')->all())->toBe(['started', 'line_added', 'line_added', 'line_voided', 'line_added', 'submitted']);
});

test('only reviewed applications can start and duplicate starts are refused', function () {
    $staff = Admin::factory()->create();
    $application = BusinessPermitApplication::factory()->create(['status' => 'submitted']);
    $this->actingAs($staff, 'admin')->post(route('admin.permit-assessments.start', $application->id))->assertSessionHasErrors('assessment');
    DB::table('business_permit_applications')->where('id', $application->id)->update(['status' => 'reviewed']);
    $this->post(route('admin.permit-assessments.start', $application->id))->assertRedirect();
    $this->post(route('admin.permit-assessments.start', $application->id))->assertSessionHasErrors('assessment');
    expect(DB::table('business_permit_assessments')->where('application_id', $application->id)->count())->toBe(1);
});

test('assessment requires its own staff permission and validates the amount and source', function () {
    $application = BusinessPermitApplication::factory()->create(['status' => 'reviewed']);
    $role = Role::factory()->create(['permission_type' => 'custom', 'permissions' => ['business-permits']]);
    $reviewer = Admin::factory()->create(['role_id' => $role->id]);
    $this->actingAs($reviewer, 'admin')->get(route('admin.permit-assessments.index'))->assertStatus(401);
    $this->post(route('admin.permit-assessments.start', $application->id))->assertStatus(401);
    $staff = Admin::factory()->create();
    $this->actingAs($staff, 'admin')->post(route('admin.permit-assessments.start', $application->id))->assertRedirect();
    $assessmentId = DB::table('business_permit_assessments')->where('application_id', $application->id)->value('id');
    $this->post(route('admin.permit-assessments.lines.add', $assessmentId), ['description' => 'Invalid', 'amount' => '1.234', 'source_reference' => ''])->assertSessionHasErrors(['amount', 'source_reference']);
    expect(DB::table('business_permit_assessment_lines')->where('assessment_id', $assessmentId)->count())->toBe(0);
});

test('the lifecycle scenario rolls back its synthetic data', function () {
    $before = DB::table('business_permit_applications')->count();
    $this->artisan('permits:scenario')->expectsOutputToContain('public verification with limited facts')->expectsOutput('Scenario records rolled back.')->assertSuccessful();
    expect(DB::table('business_permit_applications')->count())->toBe($before);
});
