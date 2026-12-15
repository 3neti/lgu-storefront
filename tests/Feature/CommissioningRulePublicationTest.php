<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;
use Webkul\User\Models\Admin;
use Webkul\User\Models\Role;

uses(TestCase::class);

test('municipal fee rule revisions require review and are published exactly once', function () {
    $municipality = 'rules-'.Str::lower((string) Str::ulid());
    $role = Role::factory()->create(['permission_type' => 'all']);
    $admin = Admin::factory()->create(['role_id' => $role->id, 'status' => true]);
    $this->actingAs($admin, 'admin');
    $this->post(route('admin.permit-commissioning.rules.publish'), ['token' => str_repeat('0', 64)])->assertSessionHasErrors('rules');
    foreach (['treasury', 'engineering'] as $office) {
        DB::table('permit_offices')->insert(['municipality_key' => $municipality, 'code' => $office, 'name' => ucfirst($office)]);
    }
    $draft = config('permit-rule-preview');
    $draft['default']['authority'] = 'Synthetic commissioning approval';
    $rules = json_encode($draft, JSON_THROW_ON_ERROR);
    $rows = DB::table('permit_rule_revisions')->where('municipality_key', $municipality);
    $this->post(route('admin.permit-commissioning.rules.review'), ['municipality' => $municipality, 'rules' => '{'])->assertSessionHasErrors('rules');
    for ($attempt = 0; $attempt < 2; $attempt++) {
        $review = $this->post(route('admin.permit-commissioning.rules.review'), compact('municipality', 'rules'));
        $review->assertOk()->assertSee('Site visit')->assertSee('₱12.34');
        expect($rows->count())->toBe($attempt);
        $this->post(route('admin.permit-commissioning.rules.publish'), ['token' => $review->viewData('token')])->assertRedirect();
    }
    expect($rows->count())->toBe(1)
        ->and($rows->value('fingerprint'))->toBe(hash('sha256', $rules));
});

test('the fee editor previews fixed and no-charge outcomes and publishes the reviewed Engineering exception', function () {
    $municipality = 'fee-form-'.Str::lower((string) Str::ulid());
    $role = Role::factory()->create(['permission_type' => 'custom', 'permissions' => ['permit-commissioning']]);
    $admin = Admin::factory()->create(['role_id' => $role->id, 'status' => true]);
    $this->actingAs($admin, 'admin');
    foreach (['treasury', 'engineering'] as $office) {
        DB::table('permit_offices')->insert(['municipality_key' => $municipality, 'code' => $office, 'name' => ucfirst($office)]);
    }
    $form = [
        'municipality' => $municipality, 'authority' => 'TEST ONLY', 'category' => 'Manufacturing Services',
        'treasury_outcome' => 'fixed', 'treasury_fee' => '5.05', 'engineering_outcome' => 'no_charge',
        'classifications' => [
            ['sku' => 'MAYOR-MANUFACTURER-1', 'outcome' => 'inherit'],
            ['sku' => 'MAYOR-MANUFACTURER-2', 'outcome' => 'fixed', 'fee' => '7.5', 'site_visit' => '1'],
        ],
    ];
    $url = route('admin.permit-commissioning.fees.review');
    $this->get(route('admin.permit-commissioning.fees.edit'))->assertOk()->assertSee('Fee rules editor');
    $this->post($url, array_replace($form, ['treasury_fee' => '0']))->assertSessionHasErrors('treasury_fee');
    $missingOverride = $form;
    unset($missingOverride['classifications'][1]['fee']);
    $this->post($url, $missingOverride)->assertSessionHasErrors('classifications.1.fee');
    $duplicateSku = $form;
    $duplicateSku['classifications'][1]['sku'] = $duplicateSku['classifications'][0]['sku'];
    $this->post($url, $duplicateSku)->assertSessionHasErrors();

    $preview = $this->post($url, $form + ['intent' => 'preview'])
        ->assertOk()->assertSee('Classifications in this draft')->assertSee('Review for publication')
        ->assertSee('₱5.05 estimated')->assertSee('₱7.50 estimated')->assertSee('No fee rule in this draft');
    expect($preview->viewData('calculatorResult')['total_minor'])->toBe(505)
        ->and($preview->viewData('defaults'))->toBe($form);
    expect(DB::table('permit_rule_revisions')->where('municipality_key', $municipality)->exists())->toBeFalse();

    $review = $this->post($url, $form)
        ->assertOk()->assertSee('₱5.05')->assertSee('₱7.50')->assertSee('Engineering · No charge')->assertSee('Engineering · Site visit');
    $revisions = DB::table('permit_rule_revisions')->where('municipality_key', $municipality);
    expect($revisions->count())->toBe(0);
    $this->post(route('admin.permit-commissioning.rules.publish'), ['token' => $review->viewData('token')])
        ->assertRedirect(route('admin.permit-commissioning.fees.edit', ['resume' => 1]));

    $rules = json_decode($revisions->sole()->rules, true, flags: JSON_THROW_ON_ERROR);
    expect($rules['default']['fees']['treasury']['minor'])->toBe(505)
        ->and($rules['categories']['manufacturing-services']['fees']['engineering']['outcome'])->toBe('no_charge')
        ->and($rules['skus']['MAYOR-MANUFACTURER-2']['fees']['treasury']['minor'])->toBe(750)
        ->and($rules['skus']['MAYOR-MANUFACTURER-2']['exceptions']['altered-premises']['action'])->toBe('Site visit');
});
