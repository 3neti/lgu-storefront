<?php

use App\Domain\BusinessPermits\AssessmentWorkflow;
use App\Domain\BusinessPermits\BusinessPermitApplication;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;
use Webkul\User\Models\Admin;
use Webkul\User\Models\Role;

uses(TestCase::class);

function approvalStaff(array $permissions): Admin
{
    $role = Role::factory()->create(['permission_type' => 'custom', 'permissions' => $permissions]);

    return Admin::factory()->create(['role_id' => $role->id]);
}

function submittedAssessment(Admin $preparer): int
{
    $application = BusinessPermitApplication::factory()->create(['status' => 'reviewed']);
    $workflow = app(AssessmentWorkflow::class);
    $id = $workflow->start($application->id, $preparer->id, $preparer->name);
    $workflow->addLine($id, ['description' => 'Mayor fee', 'amount' => '300.25', 'source_reference' => 'Schedule reference'], $preparer->id, $preparer->name);
    $workflow->submit($id, $preparer->id, $preparer->name);

    return $id;
}

test('separately authorized staff verify and approve the same locked snapshot', function () {
    $preparer = approvalStaff(['permit-assessments']);
    $verifier = approvalStaff(['permit-assessments', 'permit-assessments.verify']);
    $approver = approvalStaff(['permit-assessments', 'permit-assessments.approve']);
    $id = submittedAssessment($preparer);
    $this->actingAs($verifier, 'admin')->get(route('admin.permit-assessments.show', $id))->assertOk()->assertSee('Verify snapshot');
    $this->post(route('admin.permit-assessments.verify', $id))->assertRedirect();
    $record = DB::table('business_permit_assessments')->find($id);
    expect($record->status)->toBe('verified')->and($record->verified_by)->toBe($verifier->id)->and($record->verified_hash)->toBe($record->snapshot_hash);
    $this->actingAs($approver, 'admin')->get(route('admin.permit-assessments.show', $id))->assertSee('Approve assessment');
    $this->post(route('admin.permit-assessments.approve', $id))->assertRedirect();
    $record = DB::table('business_permit_assessments')->find($id);
    expect($record->status)->toBe('approved')->and($record->approved_by)->toBe($approver->id)->and($record->approved_hash)->toBe($record->snapshot_hash)->and($record->submitted_total)->toBe('300.25');
    $this->get(route('admin.permit-assessments.show', $id))->assertSee('Approved assessment');
    expect(DB::table('business_permit_assessment_events')->where('assessment_id', $id)->orderBy('id')->pluck('action')->all())->toBe(['started', 'line_added', 'submitted', 'verified', 'approved']);
    $this->post(route('admin.permit-assessments.approve', $id))->assertSessionHasErrors('assessment');
});

test('permission, order and distinct actor restrictions are enforced', function () {
    $preparer = approvalStaff(['permit-assessments', 'permit-assessments.verify', 'permit-assessments.approve']);
    $verifier = approvalStaff(['permit-assessments', 'permit-assessments.verify', 'permit-assessments.approve']);
    $unprivileged = approvalStaff(['permit-assessments']);
    $id = submittedAssessment($preparer);
    $this->actingAs($unprivileged, 'admin')->post(route('admin.permit-assessments.verify', $id))->assertStatus(401);
    $this->post(route('admin.permit-assessments.approve', $id))->assertStatus(401);
    $this->actingAs($preparer, 'admin')->post(route('admin.permit-assessments.verify', $id))->assertSessionHasErrors('assessment');
    $this->post(route('admin.permit-assessments.approve', $id))->assertSessionHasErrors('assessment');
    $this->actingAs($verifier, 'admin')->post(route('admin.permit-assessments.verify', $id))->assertRedirect();
    $this->post(route('admin.permit-assessments.approve', $id))->assertSessionHasErrors('assessment');
    $this->actingAs($preparer, 'admin')->post(route('admin.permit-assessments.approve', $id))->assertSessionHasErrors('assessment');
    expect(DB::table('business_permit_assessments')->where('id', $id)->value('status'))->toBe('verified');
});

test('modified and older unsealed assessments cannot be verified or approved', function () {
    $preparer = approvalStaff(['permit-assessments']);
    $verifier = approvalStaff(['permit-assessments', 'permit-assessments.verify']);
    $approver = approvalStaff(['permit-assessments', 'permit-assessments.approve']);
    $id = submittedAssessment($preparer);
    $lineId = DB::table('business_permit_assessment_lines')->where('assessment_id', $id)->value('id');
    DB::table('business_permit_assessment_lines')->where('id', $lineId)->update(['amount' => '301.25']);
    $this->actingAs($verifier, 'admin')->post(route('admin.permit-assessments.verify', $id))->assertSessionHasErrors('assessment');
    DB::table('business_permit_assessment_lines')->where('id', $lineId)->update(['amount' => '300.25']);
    $this->post(route('admin.permit-assessments.verify', $id))->assertRedirect();
    DB::table('business_permit_assessments')->where('id', $id)->update(['submitted_total' => '999.00']);
    $this->actingAs($approver, 'admin')->post(route('admin.permit-assessments.approve', $id))->assertSessionHasErrors('assessment');
    $legacy = submittedAssessment($preparer);
    DB::table('business_permit_assessments')->where('id', $legacy)->update(['snapshot_data' => null, 'snapshot_hash' => null]);
    $this->actingAs($verifier, 'admin')->post(route('admin.permit-assessments.verify', $legacy))->assertSessionHasErrors('assessment');
    expect(DB::table('business_permit_assessments')->where('id', $id)->value('status'))->toBe('verified')
        ->and(DB::table('business_permit_assessments')->where('id', $legacy)->value('status'))->toBe('submitted');
});
