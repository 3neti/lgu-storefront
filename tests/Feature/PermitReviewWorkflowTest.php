<?php

use App\Domain\BusinessPermits\ApplicationStatus;
use App\Domain\BusinessPermits\BusinessPermitApplication;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;
use Webkul\Customer\Models\Customer;
use Webkul\User\Models\Admin;
use Webkul\User\Models\Role;

uses(TestCase::class);

test('an applicant and reviewer can complete the correction and review flow with an audit history', function () {
    $customer = Customer::factory()->create();
    $application = BusinessPermitApplication::factory()->create(['customer_id' => $customer->id]);
    $role = Role::factory()->create(['permission_type' => 'custom', 'permissions' => ['business-permits']]);
    $staff = Admin::factory()->create(['role_id' => $role->id]);

    $this->actingAs($customer, 'customer')->post(route('business-permits.submit', $application))->assertRedirect();
    expect($application->fresh()->status)->toBe(ApplicationStatus::Submitted);
    $this->put(route('business-permits.update', $application), ['business_name' => 'Unauthorized edit'])->assertSessionHasErrors('workflow');
    $this->post(route('business-permits.submit', $application))->assertSessionHasErrors('workflow');

    $this->actingAs($staff, 'admin')->get(route('admin.business-permits.index'))->assertOk()->assertSee($application->business_name);
    $this->get(route('admin.business-permits.show', $application))->assertOk()->assertSee('Start review');
    $this->post(route('admin.business-permits.review', $application), ['status' => 'under_review'])->assertRedirect();
    $this->post(route('admin.business-permits.review', $application), ['status' => 'changes_requested'])->assertSessionHasErrors('note');
    $this->post(route('admin.business-permits.review', $application), ['status' => 'changes_requested', 'note' => 'Please correct your address.'])->assertRedirect();

    $this->actingAs($customer, 'customer')->get(route('business-permits.edit', $application))->assertSee('Please correct your address.');
    $this->put(route('business-permits.update', $application), ['business_name' => 'Corrected Business', 'owner_name' => 'Owner', 'business_address' => 'Updated address', 'nature_of_business' => 'Retail', 'contact_number' => '12345'])->assertRedirect();
    $this->post(route('business-permits.submit', $application))->assertRedirect();
    $this->actingAs($staff, 'admin')->post(route('admin.business-permits.review', $application), ['status' => 'under_review'])->assertRedirect();
    $this->post(route('admin.business-permits.review', $application), ['status' => 'reviewed'])->assertRedirect();
    expect($application->fresh()->status)->toBe(ApplicationStatus::Reviewed);
    expect(DB::table('business_permit_application_events')->where('application_id', $application->id)->orderBy('id')->pluck('to_status')->all())->toBe(['submitted', 'under_review', 'changes_requested', 'submitted', 'under_review', 'reviewed']);
    $this->get(route('admin.business-permits.index'))->assertOk()->assertDontSee('Corrected Business');
});

test('submission requires complete details and belongs to the applicant', function () {
    $customer = Customer::factory()->create();
    $other = Customer::factory()->create();
    $application = BusinessPermitApplication::factory()->create(['customer_id' => $customer->id, 'business_name' => null]);
    $this->actingAs($other, 'customer')->post(route('business-permits.submit', $application))->assertNotFound();
    $this->actingAs($customer, 'customer')->post(route('business-permits.submit', $application))->assertSessionHasErrors('business_name');
    expect($application->fresh()->status)->toBe(ApplicationStatus::Draft);
    expect(DB::table('business_permit_application_events')->where('application_id', $application->id)->count())->toBe(0);
});

test('staff access requires the review permission and invalid transitions cannot bypass the state machine', function () {
    $application = BusinessPermitApplication::factory()->create(['status' => 'submitted']);
    $role = Role::factory()->create(['permission_type' => 'custom', 'permissions' => ['dashboard']]);
    $staff = Admin::factory()->create(['role_id' => $role->id]);
    $this->actingAs($staff, 'admin')->get(route('admin.business-permits.index'))->assertStatus(401);
    $this->post(route('admin.business-permits.review', $application), ['status' => 'reviewed'])->assertStatus(401);

    $allowedRole = Role::factory()->create(['permission_type' => 'custom', 'permissions' => ['business-permits']]);
    $reviewer = Admin::factory()->create(['role_id' => $allowedRole->id]);
    $this->actingAs($reviewer, 'admin')->post(route('admin.business-permits.review', $application), ['status' => 'reviewed'])->assertSessionHasErrors('workflow');
    expect($application->fresh()->status)->toBe(ApplicationStatus::Submitted);
    expect(DB::table('business_permit_application_events')->where('application_id', $application->id)->count())->toBe(0);
});
