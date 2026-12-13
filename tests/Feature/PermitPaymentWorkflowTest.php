<?php

use App\Domain\BusinessPermits\AssessmentWorkflow;
use App\Domain\BusinessPermits\BusinessPermitApplication;
use App\Domain\BusinessPermits\PaymentWorkflow;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;
use Webkul\Customer\Models\Customer;
use Webkul\User\Models\Admin;
use Webkul\User\Models\Role;

uses(TestCase::class);

function approvedPermitPayment(): array
{
    $customer = Customer::factory()->create();
    $preparer = Admin::factory()->create();
    $verifier = Admin::factory()->create();
    $approver = Admin::factory()->create();
    $application = BusinessPermitApplication::factory()->create(['customer_id' => $customer->id, 'status' => 'reviewed']);
    $workflow = app(AssessmentWorkflow::class);
    $assessmentId = $workflow->start($application->id, $preparer->id, $preparer->name);
    $workflow->addLine($assessmentId, ['description' => 'Fee', 'amount' => '300.30', 'source_reference' => 'Schedule'], $preparer->id, $preparer->name);
    $workflow->submit($assessmentId, $preparer->id, $preparer->name);
    $workflow->verify($assessmentId, $verifier->id, $verifier->name);
    $workflow->approve($assessmentId, $approver->id, $approver->name);

    return [$customer, $preparer, $application, $assessmentId];
}

test('preparing a payment is idempotent and requires an unchanged approved assessment', function () {
    [$customer, $staff, $application, $assessmentId] = approvedPermitPayment();
    $this->actingAs($staff, 'admin')->post(route('admin.permit-payments.prepare', $assessmentId))->assertRedirect();
    $this->post(route('admin.permit-payments.prepare', $assessmentId))->assertRedirect();
    $payment = DB::table('business_permit_payment_requests')->where('assessment_id', $assessmentId)->sole();
    expect($payment->amount_minor)->toBe(30030)->and($payment->status)->toBe('ready');
    $this->actingAs($customer, 'customer')->get(route('business-permits.payment.show', $payment->id))->assertOk()->assertSee('300.30')->assertSee('not configured');
    $other = Customer::factory()->create();
    $this->actingAs($other, 'customer')->get(route('business-permits.payment.show', $payment->id))->assertNotFound();
    DB::table('business_permit_assessments')->where('id', $assessmentId)->update(['submitted_total' => '999.00']);
    $this->actingAs($staff, 'admin')->post(route('admin.permit-payments.prepare', $assessmentId))->assertSessionHasErrors();
    expect(DB::table('business_permit_payment_requests')->where('assessment_id', $assessmentId)->count())->toBe(1);
});

test('x-change instructions and provider confirmation stay separate from treasury collection', function () {
    Http::preventStrayRequests();
    [$customer, $staff, $application, $assessmentId] = approvedPermitPayment();
    $id = app(PaymentWorkflow::class)->prepare($assessmentId, $staff->id);
    $payment = DB::table('business_permit_payment_requests')->find($id);
    config()->set('services.x_change_qr', ['enabled' => true, 'base_url' => 'https://xchange.example.test', 'client_id' => 'test-client', 'client_secret' => 'test-secret', 'settlement_rail' => 'INSTAPAY']);
    Http::fake(function (Request $request) use ($payment) {
        if (str_ends_with($request->url(), '/oauth/token')) {
            return Http::response(['access_token' => 'test-token'], 200);
        }
        if (str_ends_with($request->url(), '/payment-attempts')) {
            return Http::response(['data' => ['external_reference' => $payment->external_reference, 'attempt' => ['reference' => 'ATTEMPT-1', 'status' => 'awaiting_payment', 'amount_minor' => 30030, 'currency' => 'PHP', 'expires_at' => now()->addMinutes(10)->toIso8601String(), 'qr_code' => ['mime_type' => 'image/png', 'base64_payload' => base64_encode("\x89PNG\r\n\x1a\nfixture")]]]], 201);
        }
        if ($request->method() === 'POST' && str_ends_with($request->url(), '/pay-codes')) {
            return Http::response(['data' => ['code' => 'PAYCODE1', 'external_reference' => $payment->external_reference]], 201);
        }

        return Http::response(['data' => ['external_reference' => $payment->external_reference, 'currency' => 'PHP', 'status' => ['is_terminal' => false], 'collection' => ['target_amount_minor' => 30030, 'collected_total_minor' => 30030, 'is_fully_collected' => true]]], 200);
    });
    $this->actingAs($customer, 'customer')->post(route('business-permits.payment.initiate', $id))->assertRedirect();
    $this->get(route('business-permits.payment.show', $id))->assertOk()->assertSee('QR Ph payment instructions');
    Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/pay-codes') && $request['target_amount'] === '300.30' && $request->hasHeader('Idempotency-Key', $payment->issue_key));
    Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/payment-attempts') && $request->hasHeader('Idempotency-Key', $payment->attempt_key));
    $this->post(route('business-permits.payment.check', $id))->assertRedirect();
    expect(DB::table('business_permit_payment_requests')->where('id', $id)->value('status'))->toBe('provider_confirmed');
    $this->get(route('business-permits.payment.show', $id))->assertSee('Treasury collection and official receipt are separate');
    $this->post(route('business-permits.payment.initiate', $id))->assertSessionHasErrors('payment');
});

test('unconfigured QR does not initiate and cross-account access is denied', function () {
    Http::preventStrayRequests();
    [$customer, $staff, $application, $assessmentId] = approvedPermitPayment();
    $id = app(PaymentWorkflow::class)->prepare($assessmentId, $staff->id);
    $other = Customer::factory()->create();
    $this->actingAs($other, 'customer')->post(route('business-permits.payment.initiate', $id))->assertNotFound();
    $this->actingAs($customer, 'customer')->post(route('business-permits.payment.initiate', $id))->assertSessionHasErrors('payment');
    Http::assertNothingSent();
    expect(DB::table('business_permit_payment_requests')->where('id', $id)->value('status'))->toBe('ready');
});

test('a temporary QR failure retries the same idempotency keys and never creates a second payment', function () {
    Http::preventStrayRequests();
    [$customer, $staff, $application, $assessmentId] = approvedPermitPayment();
    $id = app(PaymentWorkflow::class)->prepare($assessmentId, $staff->id);
    $payment = DB::table('business_permit_payment_requests')->find($id);
    config()->set('services.x_change_qr', ['enabled' => true, 'base_url' => 'https://xchange.example.test', 'client_id' => 'test-client', 'client_secret' => 'test-secret', 'settlement_rail' => 'INSTAPAY']);
    $attemptCalls = 0;
    Http::fake(function (Request $request) use ($payment, &$attemptCalls) {
        if (str_ends_with($request->url(), '/oauth/token')) {
            return Http::response(['access_token' => 'test-token'], 200);
        }
        if (str_ends_with($request->url(), '/payment-attempts')) {
            if (++$attemptCalls === 1) {
                return Http::response([], 503);
            }

            return Http::response(['data' => ['external_reference' => $payment->external_reference, 'attempt' => ['reference' => 'ATTEMPT-1', 'status' => 'awaiting_payment', 'amount_minor' => 30030, 'currency' => 'PHP', 'expires_at' => now()->addMinutes(10)->toIso8601String(), 'qr_code' => ['mime_type' => 'image/png', 'base64_payload' => base64_encode("\x89PNG\r\n\x1a\nfixture")]]]], 201);
        }

        return Http::response(['data' => ['code' => 'PAYCODE1', 'external_reference' => $payment->external_reference]], 201);
    });
    $this->actingAs($customer, 'customer')->post(route('business-permits.payment.initiate', $id))->assertSessionHasErrors('payment');
    expect(DB::table('business_permit_payment_requests')->where('id', $id)->value('status'))->toBe('ready');
    $this->post(route('business-permits.payment.initiate', $id))->assertRedirect();
    expect($attemptCalls)->toBe(2)->and(DB::table('business_permit_payment_requests')->where('assessment_id', $assessmentId)->count())->toBe(1);
    expect(Http::recorded(fn (Request $request) => $request->method() === 'POST' && str_ends_with($request->url(), '/pay-codes'))->count())->toBe(1);
    expect(Http::recorded(fn (Request $request) => str_ends_with($request->url(), '/payment-attempts'))->count())->toBe(2);
    Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/payment-attempts') && $request->hasHeader('Idempotency-Key', $payment->attempt_key));
});

test('mismatched provider collection goes to review without allowing another QR', function () {
    Http::preventStrayRequests();
    [$customer, $staff, $application, $assessmentId] = approvedPermitPayment();
    $id = app(PaymentWorkflow::class)->prepare($assessmentId, $staff->id);
    $payment = DB::table('business_permit_payment_requests')->find($id);
    config()->set('services.x_change_qr', ['enabled' => true, 'base_url' => 'https://xchange.example.test', 'client_id' => 'test-client', 'client_secret' => 'test-secret', 'settlement_rail' => 'INSTAPAY']);
    Http::fake(function (Request $request) use ($payment) {
        if (str_ends_with($request->url(), '/oauth/token')) {
            return Http::response(['access_token' => 'test-token'], 200);
        }
        if (str_ends_with($request->url(), '/payment-attempts')) {
            return Http::response(['data' => ['external_reference' => $payment->external_reference, 'attempt' => ['reference' => 'ATTEMPT-1', 'status' => 'awaiting_payment', 'amount_minor' => 30030, 'currency' => 'PHP', 'expires_at' => now()->addMinutes(10)->toIso8601String(), 'qr_code' => ['mime_type' => 'image/png', 'base64_payload' => base64_encode("\x89PNG\r\n\x1a\nfixture")]]]], 201);
        }
        if ($request->method() === 'POST') {
            return Http::response(['data' => ['code' => 'PAYCODE1', 'external_reference' => $payment->external_reference]], 201);
        }

        return Http::response(['data' => ['external_reference' => $payment->external_reference, 'currency' => 'PHP', 'status' => ['is_terminal' => false], 'collection' => ['target_amount_minor' => 30030, 'collected_total_minor' => 20000, 'is_fully_collected' => false]]], 200);
    });
    $this->actingAs($customer, 'customer')->post(route('business-permits.payment.initiate', $id))->assertRedirect();
    $this->actingAs($staff, 'admin')->post(route('admin.permit-payments.reconcile', $id))->assertRedirect();
    expect(DB::table('business_permit_payment_requests')->where('id', $id)->value('status'))->toBe('review_required');
    expect(DB::table('business_permit_payment_events')->where('payment_id', $id)->where('action', 'review_required')->where('actor_type', 'admin')->where('actor_id', $staff->id)->exists())->toBeTrue();
    $this->actingAs($customer, 'customer')->post(route('business-permits.payment.initiate', $id))->assertSessionHasErrors('payment');
    $this->get(route('business-permits.payment.show', $id))->assertSee('Do not pay again');
});

test('invalid provider instructions are quarantined without exposing a QR or allowing another attempt', function () {
    Http::preventStrayRequests();
    [$customer, $staff, $application, $assessmentId] = approvedPermitPayment();
    $id = app(PaymentWorkflow::class)->prepare($assessmentId, $staff->id);
    $payment = DB::table('business_permit_payment_requests')->find($id);
    config()->set('services.x_change_qr', ['enabled' => true, 'base_url' => 'https://xchange.example.test', 'client_id' => 'test-client', 'client_secret' => 'test-secret', 'settlement_rail' => 'INSTAPAY']);
    Http::fake(function (Request $request) use ($payment) {
        if (str_ends_with($request->url(), '/oauth/token')) {
            return Http::response(['access_token' => 'test-token'], 200);
        }
        if (str_ends_with($request->url(), '/payment-attempts')) {
            return Http::response(['data' => ['external_reference' => $payment->external_reference, 'attempt' => ['reference' => 'ATTEMPT-1', 'status' => 'awaiting_payment', 'amount_minor' => 1, 'currency' => 'PHP', 'expires_at' => now()->addMinutes(10)->toIso8601String(), 'qr_code' => ['mime_type' => 'image/png', 'base64_payload' => base64_encode("\x89PNG\r\n\x1a\nfixture")]]]], 201);
        }

        return Http::response(['data' => ['code' => 'PAYCODE1', 'external_reference' => $payment->external_reference]], 201);
    });
    $this->actingAs($customer, 'customer')->post(route('business-permits.payment.initiate', $id))->assertSessionHasErrors('payment');
    $updated = DB::table('business_permit_payment_requests')->find($id);
    expect($updated->status)->toBe('review_required')->and($updated->qr_image)->toBeNull();
    $this->post(route('business-permits.payment.initiate', $id))->assertSessionHasErrors('payment');
    expect(Http::recorded(fn (Request $request) => str_ends_with($request->url(), '/payment-attempts'))->count())->toBe(1);
});

test('authorized staff can reconcile a paid request exactly once without customer involvement', function () {
    Http::preventStrayRequests();
    [$customer, $staff, $application, $assessmentId] = approvedPermitPayment();
    $id = app(PaymentWorkflow::class)->prepare($assessmentId, $staff->id);
    $payment = DB::table('business_permit_payment_requests')->find($id);
    DB::table('business_permit_payment_requests')->where('id', $id)->update(['status' => 'awaiting_payment', 'pay_code' => Crypt::encryptString('PAYCODE1'), 'qr_image' => Crypt::encryptString('qr')]);
    config()->set('services.x_change_qr', ['enabled' => true, 'base_url' => 'https://xchange.example.test', 'client_id' => 'test-client', 'client_secret' => 'test-secret']);
    Http::fake(fn (Request $request) => str_ends_with($request->url(), '/oauth/token')
        ? Http::response(['access_token' => 'test-token'])
        : Http::response(['data' => ['external_reference' => $payment->external_reference, 'currency' => 'PHP', 'status' => ['is_terminal' => true], 'collection' => ['target_amount_minor' => 30030, 'collected_total_minor' => 30030, 'is_fully_collected' => true]]]));
    $role = Role::factory()->create(['permission_type' => 'custom', 'permissions' => ['business-permits']]);
    $unauthorized = Admin::factory()->create(['role_id' => $role->id]);
    $this->actingAs($unauthorized, 'admin')->post(route('admin.permit-payments.reconcile', $id))->assertStatus(401);
    Http::assertNothingSent();
    $this->actingAs($staff, 'admin')->post(route('admin.permit-payments.reconcile', $id))->assertRedirect();
    $this->post(route('admin.permit-payments.reconcile', $id))->assertRedirect();
    $updated = DB::table('business_permit_payment_requests')->find($id);
    expect($updated->status)->toBe('provider_confirmed')->and($updated->provider_collected_minor)->toBe(30030)->and($updated->qr_image)->toBeNull();
    expect(DB::table('business_permit_payment_events')->where('payment_id', $id)->where('action', 'provider_confirmed')->where('actor_type', 'admin')->where('actor_id', $staff->id)->count())->toBe(1);
    Http::assertSentCount(2);
});
