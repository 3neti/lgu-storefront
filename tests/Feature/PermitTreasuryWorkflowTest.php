<?php

use App\Domain\BusinessPermits\AssessmentWorkflow;
use App\Domain\BusinessPermits\BusinessPermitApplication;
use App\Domain\BusinessPermits\PaymentWorkflow;
use App\Domain\BusinessPermits\TreasuryWorkflow;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;
use Webkul\Customer\Models\Customer;
use Webkul\User\Models\Admin;
use Webkul\User\Models\Role;

uses(TestCase::class);

function confirmedTreasuryPayment(): array
{
    $customer = Customer::factory()->create();
    $preparer = Admin::factory()->create();
    $verifier = Admin::factory()->create();
    $approver = Admin::factory()->create();
    $application = BusinessPermitApplication::factory()->create(['customer_id' => $customer->id, 'status' => 'reviewed']);
    $assessments = app(AssessmentWorkflow::class);
    $assessmentId = $assessments->start($application->id, $preparer->id, $preparer->name);
    $assessments->addLine($assessmentId, ['description' => 'Permit fee', 'amount' => '300.30', 'source_reference' => 'Schedule'], $preparer->id, $preparer->name);
    $assessments->submit($assessmentId, $preparer->id, $preparer->name);
    $assessments->verify($assessmentId, $verifier->id, $verifier->name);
    $assessments->approve($assessmentId, $approver->id, $approver->name);
    $paymentId = app(PaymentWorkflow::class)->prepare($assessmentId, $preparer->id);
    DB::table('business_permit_payment_requests')->where('id', $paymentId)->update(['status' => 'provider_confirmed', 'attempt_reference' => 'attempt', 'provider_target_minor' => 30030, 'provider_collected_minor' => 30030, 'provider_checked_at' => now(), 'provider_confirmed_at' => now()]);

    return [$customer, $preparer, $paymentId];
}

test('treasury records one confirmed collection and manually numbered receipt visible only to its owner', function () {
    [$customer, $staff, $paymentId] = confirmedTreasuryPayment();
    $role = Role::factory()->create(['permission_type' => 'custom', 'permissions' => ['business-permits']]);
    $otherStaff = Admin::factory()->create(['role_id' => $role->id]);
    $this->actingAs($otherStaff, 'admin')->post(route('admin.permit-treasury.collect', $paymentId))->assertStatus(401);
    $this->post(route('admin.permit-treasury.receipt', $paymentId), ['receipt_number' => '0000123', 'receipt_date' => now()->toDateString()])->assertStatus(401);
    $this->actingAs($staff, 'admin')->get(route('admin.permit-treasury.index'))->assertOk()->assertSee('Awaiting collection');
    $this->post(route('admin.permit-treasury.receipt', $paymentId), ['receipt_number' => '0000123', 'receipt_date' => now()->toDateString()])->assertSessionHasErrors('receipt');
    $this->post(route('admin.permit-treasury.collect', $paymentId))->assertRedirect();
    $this->post(route('admin.permit-treasury.collect', $paymentId))->assertRedirect();
    $this->get(route('admin.permit-treasury.show', $paymentId))->assertOk()->assertSee('Record receipt details');
    $data = ['receipt_number' => '0000123', 'receipt_date' => now()->toDateString()];
    $this->post(route('admin.permit-treasury.receipt', $paymentId), $data)->assertRedirect();
    $this->post(route('admin.permit-treasury.receipt', $paymentId), $data)->assertRedirect();
    expect(DB::table('business_permit_collections')->where('payment_id', $paymentId)->count())->toBe(1);
    expect(DB::table('business_permit_receipts')->where('receipt_number', '0000123')->count())->toBe(1);
    $this->actingAs($customer, 'customer')->get(route('business-permits.payment.show', $paymentId))->assertOk()->assertSee('0000123');
    $other = Customer::factory()->create();
    $this->actingAs($other, 'customer')->get(route('business-permits.payment.show', $paymentId))->assertNotFound();
});

test('collection requires complete matching provider evidence and an unchanged assessment', function () {
    [$customer, $staff, $paymentId] = confirmedTreasuryPayment();
    DB::table('business_permit_payment_requests')->where('id', $paymentId)->update(['provider_collected_minor' => 1]);
    expect(fn () => app(TreasuryWorkflow::class)->recordCollection($paymentId, $staff->id, $staff->name))->toThrow(ValidationException::class);
    DB::table('business_permit_payment_requests')->where('id', $paymentId)->update(['provider_collected_minor' => 30030, 'status' => 'awaiting_payment']);
    expect(fn () => app(TreasuryWorkflow::class)->recordCollection($paymentId, $staff->id, $staff->name))->toThrow(ValidationException::class);
    DB::table('business_permit_payment_requests')->where('id', $paymentId)->update(['status' => 'provider_confirmed']);
    $assessmentId = DB::table('business_permit_payment_requests')->where('id', $paymentId)->value('assessment_id');
    DB::table('business_permit_assessments')->where('id', $assessmentId)->update(['submitted_total' => '999.00']);
    expect(fn () => app(TreasuryWorkflow::class)->recordCollection($paymentId, $staff->id, $staff->name))->toThrow(ValidationException::class);
    expect(DB::table('business_permit_collections')->where('payment_id', $paymentId)->count())->toBe(0);
});

test('receipt numbers cannot be reused or changed and invalid dates are rejected', function () {
    [$customer, $staff, $paymentId] = confirmedTreasuryPayment();
    [$secondCustomer, $secondStaff, $secondPaymentId] = confirmedTreasuryPayment();
    $treasury = app(TreasuryWorkflow::class);
    $firstCollection = $treasury->recordCollection($paymentId, $staff->id, $staff->name);
    $secondCollection = $treasury->recordCollection($secondPaymentId, $staff->id, $staff->name);
    $date = now()->toDateString();
    $treasury->recordReceipt($paymentId, '0000123', $date, $staff->id, $staff->name);
    expect(fn () => $treasury->recordReceipt($secondPaymentId, '0000123', $date, $staff->id, $staff->name))->toThrow(ValidationException::class);
    expect(fn () => $treasury->recordReceipt($paymentId, '0000124', $date, $staff->id, $staff->name))->toThrow(ValidationException::class);
    expect(fn () => $treasury->recordReceipt($secondPaymentId, '0000124', now()->addDay()->toDateString(), $staff->id, $staff->name))->toThrow(ValidationException::class);
    expect(DB::table('business_permit_receipts')->whereIn('collection_id', [$firstCollection, $secondCollection])->count())->toBe(1);
});
