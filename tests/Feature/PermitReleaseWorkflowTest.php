<?php

use App\Domain\BusinessPermits\AssessmentWorkflow;
use App\Domain\BusinessPermits\BusinessPermitApplication;
use App\Domain\BusinessPermits\PaymentWorkflow;
use App\Domain\BusinessPermits\PermitDocument;
use App\Domain\BusinessPermits\PermitReleaseWorkflow;
use App\Domain\BusinessPermits\TreasuryWorkflow;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;
use Webkul\Customer\Models\Customer;
use Webkul\User\Models\Admin;
use Webkul\User\Models\Role;

uses(TestCase::class);

function receiptBackedApplication(string $receiptNumber): array
{
    $customer = Customer::factory()->create();
    $preparer = Admin::factory()->create();
    $verifier = Admin::factory()->create();
    $approver = Admin::factory()->create();
    $application = BusinessPermitApplication::factory()->create(['customer_id' => $customer->id, 'status' => 'reviewed']);
    $assessments = app(AssessmentWorkflow::class);
    $assessmentId = $assessments->start($application->id, $preparer->id, $preparer->name);
    $assessments->addLine($assessmentId, ['description' => 'Fee', 'amount' => '300.30', 'source_reference' => 'Schedule'], $preparer->id, $preparer->name);
    $assessments->submit($assessmentId, $preparer->id, $preparer->name);
    $assessments->verify($assessmentId, $verifier->id, $verifier->name);
    $assessments->approve($assessmentId, $approver->id, $approver->name);
    $paymentId = app(PaymentWorkflow::class)->prepare($assessmentId, $preparer->id);
    DB::table('business_permit_payment_requests')->where('id', $paymentId)->update(['status' => 'provider_confirmed', 'attempt_reference' => 'attempt', 'provider_target_minor' => 30030, 'provider_collected_minor' => 30030, 'provider_checked_at' => now(), 'provider_confirmed_at' => now()]);
    $treasury = app(TreasuryWorkflow::class);
    $treasury->recordCollection($paymentId, $preparer->id, $preparer->name);
    if ($receiptNumber !== '') {
        $treasury->recordReceipt($paymentId, $receiptNumber, now()->toDateString(), $preparer->id, $preparer->name);
    }

    return [$customer, $preparer, $application, $paymentId];
}

test('staff records authorization and actual release after an official receipt', function () {
    [$customer, $staff, $application] = receiptBackedApplication('0000123');
    $role = Role::factory()->create(['permission_type' => 'custom', 'permissions' => ['permit-release']]);
    $viewer = Admin::factory()->create(['role_id' => $role->id]);
    $this->actingAs($viewer, 'admin')->get(route('admin.permit-release.index'))->assertOk()->assertSee('0000123');
    $this->post(route('admin.permit-release.authorize', $application->id), ['authorization_reference' => 'AUTH-1', 'requirements_confirmed' => '1'])->assertStatus(401);
    $this->post(route('admin.permit-release.release', $application->id), ['permit_number' => 'BP-001', 'released_to' => 'Owner', 'handover_confirmed' => '1'])->assertStatus(401);
    $this->actingAs($staff, 'admin')->post(route('admin.permit-release.release', $application->id), ['permit_number' => 'BP-001', 'released_to' => 'Owner', 'handover_confirmed' => '1'])->assertSessionHasErrors('release');
    $this->post(route('admin.permit-release.authorize', $application->id), ['authorization_reference' => 'AUTH-1'])->assertSessionHasErrors('requirements_confirmed');
    $this->post(route('admin.permit-release.authorize', $application->id), ['authorization_reference' => 'AUTH-1', 'requirements_confirmed' => '1'])->assertRedirect();
    $this->post(route('admin.permit-release.authorize', $application->id), ['authorization_reference' => 'AUTH-1', 'requirements_confirmed' => '1'])->assertRedirect();
    $this->get(route('admin.permit-release.show', $application->id))->assertOk()->assertSee('AUTH-1')->assertSee('Record release');
    $preview = $this->get(route('admin.permit-release.document', $application->id))->assertOk()->assertHeader('Content-Type', 'application/pdf');
    expect($preview->getContent())->toStartWith('%PDF-');
    $this->actingAs($customer, 'customer')->get(route('business-permits.document', $application))->assertNotFound();
    $this->actingAs($staff, 'admin');
    $this->post(route('admin.permit-release.release', $application->id), ['permit_number' => 'BP-001', 'released_to' => 'Owner'])->assertSessionHasErrors('handover_confirmed');
    $release = ['permit_number' => 'BP-001', 'released_to' => 'Owner', 'handover_confirmed' => '1'];
    $this->post(route('admin.permit-release.release', $application->id), $release)->assertRedirect();
    $this->post(route('admin.permit-release.release', $application->id), $release)->assertRedirect();
    $this->get(route('admin.permit-release.show', $application->id))->assertOk()->assertSee('BP-001');
    expect(DB::table('business_permit_authorizations')->where('application_id', $application->id)->count())->toBe(1);
    $this->actingAs($customer, 'customer')->get(route('business-permits.edit', $application))->assertOk()->assertSee('BP-001');
    $pdf = $this->get(route('business-permits.document', $application))->assertOk()->assertHeader('Content-Type', 'application/pdf');
    expect($pdf->getContent())->toStartWith('%PDF-');
    $other = Customer::factory()->create();
    $this->actingAs($other, 'customer')->get(route('business-permits.edit', $application))->assertNotFound();
    $this->get(route('business-permits.document', $application))->assertNotFound();
});

test('receipt and unchanged evidence are required before authorization and release', function () {
    [$customer, $staff, $application, $paymentId] = receiptBackedApplication('');
    $workflow = app(PermitReleaseWorkflow::class);
    expect(fn () => $workflow->authorize($application->id, 'AUTH-1', true, $staff->id, $staff->name))->toThrow(ValidationException::class);
    app(TreasuryWorkflow::class)->recordReceipt($paymentId, '0000456', now()->toDateString(), $staff->id, $staff->name);
    $workflow->authorize($application->id, 'AUTH-1', true, $staff->id, $staff->name);
    DB::table('business_permit_applications')->where('id', $application->id)->update(['business_name' => 'Changed business']);
    expect(fn () => $workflow->release($application->id, 'BP-002', 'Owner', $staff->id, $staff->name))->toThrow(ValidationException::class);
    expect(fn () => app(PermitDocument::class)->render($application->id))->toThrow(ValidationException::class);
    expect(DB::table('business_permit_authorizations')->where('application_id', $application->id)->value('released_at'))->toBeNull();
});

test('a permit number cannot be reused or changed on a repeated release', function () {
    [$customer, $staff, $first] = receiptBackedApplication('0000789');
    [$other, $otherStaff, $second] = receiptBackedApplication('0000790');
    $workflow = app(PermitReleaseWorkflow::class);
    $workflow->authorize($first->id, 'AUTH-1', true, $staff->id, $staff->name);
    $workflow->authorize($second->id, 'AUTH-2', true, $staff->id, $staff->name);
    $workflow->release($first->id, 'BP-003', 'Owner', $staff->id, $staff->name);
    expect(fn () => $workflow->release($second->id, 'BP-003', 'Owner', $staff->id, $staff->name))->toThrow(ValidationException::class);
    expect(fn () => $workflow->release($first->id, 'BP-004', 'Owner', $staff->id, $staff->name))->toThrow(ValidationException::class);
});
