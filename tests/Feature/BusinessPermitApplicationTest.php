<?php

use App\Domain\BusinessPermits\BusinessPermitApplication;
use Tests\TestCase;
use Webkul\Customer\Models\Customer;

uses(TestCase::class);

test('a guest is sent to sign in before starting an application', function () {
    $url = route('business-permits.create', ['fee' => 'MAYOR-MANUFACTURER-1']);

    $this->get($url)->assertRedirect(route('shop.customer.session.index'));
    $this->assertEquals($url, session('shop.url.intended'));
});

test('a customer can save and resume a draft but cannot supply its owner or fee name', function () {
    $customer = Customer::factory()->create();

    $this->actingAs($customer, 'customer')->get(route('business-permits.create', ['fee' => 'MAYOR-MANUFACTURER-1']))
        ->assertOk()->assertSee('Start your application')->assertSee('Micro industry');

    $response = $this->actingAs($customer, 'customer')->post(route('business-permits.store'), [
        'fee' => 'MAYOR-MANUFACTURER-1',
        'business_name' => 'Example Enterprise',
        'owner_name' => 'Example Owner',
        'business_address' => 'Example address',
        'customer_id' => 999999,
        'fee_name' => 'Forged fee',
    ]);

    $draft = BusinessPermitApplication::query()->where('customer_id', $customer->id)->firstOrFail();
    $response->assertRedirect(route('business-permits.edit', $draft));
    expect($draft->business_name)->toBe('Example Enterprise')
        ->and($draft->fee_sku)->toBe('MAYOR-MANUFACTURER-1')
        ->and($draft->fee_name)->not->toBe('Forged fee');
    $this->get(route('business-permits.edit', $draft))->assertOk()->assertSee('Example Enterprise')->assertSee('Not submitted');
    $this->get(route('business-permits.index'))->assertOk()->assertSee('Example Enterprise');
    $this->put(route('business-permits.update', $draft), ['business_name' => 'Updated Enterprise'])->assertRedirect();
    expect($draft->fresh()->business_name)->toBe('Updated Enterprise');
});

test('a customer cannot view or update another customer draft', function () {
    $draft = BusinessPermitApplication::factory()->create();
    $other = Customer::factory()->create();
    $this->actingAs($other, 'customer')->get(route('business-permits.edit', $draft))->assertNotFound();
    $this->put(route('business-permits.update', $draft), ['business_name' => 'Changed'])->assertNotFound();
    expect($draft->fresh()->business_name)->not->toBe('Changed');
});

test('draft creation rejects an unavailable fee and validates fields', function () {
    $customer = Customer::factory()->create();
    $this->actingAs($customer, 'customer')->post(route('business-permits.store'), ['fee' => 'INVALID'])->assertNotFound();
    $this->post(route('business-permits.store'), ['fee' => 'MAYOR-MANUFACTURER-1', 'business_name' => str_repeat('a', 256)])->assertSessionHasErrors('business_name');
    expect(BusinessPermitApplication::query()->where('customer_id', $customer->id)->exists())->toBeFalse();
});
