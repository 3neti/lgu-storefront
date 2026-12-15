<?php

use App\Domain\BusinessPermits\CommissioningRulePublication;
use App\Domain\BusinessPermits\PermitCommissioning;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\Yaml\Yaml;
use Tests\TestCase;
use Webkul\Product\Models\Product;
use Webkul\User\Models\Admin;
use Webkul\User\Models\Role;

uses(TestCase::class);

test('commissioning staff can price a draft and inspect the whole catalogue without publishing', function () {
    $permission = Role::factory()->create(['permission_type' => 'custom', 'permissions' => ['permit-commissioning']]);
    $admin = Admin::factory()->create(['role_id' => $permission->id, 'status' => true]);
    $draft = config('permit-rule-preview');
    $draft['default']['authority'] = 'Synthetic test authority';
    $draft['default']['components'] = [
        'employee' => ['office' => 'treasury', 'outcome' => 'per_employee', 'unit_minor' => 2500],
        'area' => ['office' => 'engineering', 'outcome' => 'area_band', 'bands' => [
            ['min' => '0', 'max' => '100.00', 'minor' => 15000],
            ['min' => '100.01', 'max' => null, 'minor' => 25000],
        ]],
    ];
    $input = ['sku' => 'MAYOR-MANUFACTURER-2', 'employees' => 2, 'floor_area' => '100.01', 'altered' => 'yes',
        'calculator_rules' => json_encode($draft, JSON_THROW_ON_ERROR)];
    $url = route('admin.permit-commissioning.fees.calculate');
    $unrelated = Role::factory()->create(['permission_type' => 'custom', 'permissions' => ['business-permits']]);
    $this->actingAs(Admin::factory()->create(['role_id' => $unrelated->id, 'status' => true]), 'admin')
        ->post($url, $input)->assertStatus(401);

    $counts = collect(['permit_rule_revisions', 'business_permit_assessments', 'business_permit_payment_requests'])
        ->mapWithKeys(fn ($table) => [$table => DB::table($table)->count()]);
    $this->actingAs($admin, 'admin')->get(route('admin.permit-commissioning.fees.edit'))->assertOk()->assertSee('Preview fee estimates')->assertSee('Cottage industry · Manufacturers, importers and producers');
    $response = $this->post($url, $input)->assertOk()->assertSee('Known subtotal')->assertSee('₱312.34')
        ->assertSee('100.01 and above')->assertSee('Site visit')->assertSee('No charge')->assertSee('All catalogue classifications')->assertSee('No fee rule in this draft');
    $coverage = $response->viewData('calculatorCoverage');
    expect(array_keys($coverage))->toBe(app(PermitCommissioning::class)->skus())
        ->and($coverage['MAYOR-MANUFACTURER-2']['total_minor'])->toBeNull()
        ->and($coverage['MAYOR-MANUFACTURER-2']['status'])->toBe('review_required');

    $unknown = collect(array_keys($coverage))->first(fn ($sku) => ! isset($draft['skus'][$sku]));
    expect($unknown)->not->toBeNull();
    $this->post($url, array_replace($input, ['sku' => $unknown]))->assertOk()
        ->assertSee('This classification has no commissioning rules.');
    $this->post($url, array_replace($input, ['altered' => 'no']))->assertOk()
        ->assertSee('Estimated total')->assertSee('₱312.34');
    $this->post($url, array_replace($input, ['floor_area' => '100.001', 'employees' => '-1', 'altered' => 'unknown']))
        ->assertSessionHasErrors(['floor_area', 'employees', 'altered']);
    $this->post($url, array_replace($input, ['floor_area' => '0.00']))
        ->assertSessionHasErrors('floor_area');

    $defaults = $this->post($url, array_fill_keys(array_keys($input), ''))
        ->assertOk()->assertSee('Estimated total')->assertSee('₱187.34');
    expect($defaults->viewData('calculatorInput'))->toMatchArray([
        'sku' => 'MAYOR-MANUFACTURER-1', 'employees' => 1, 'floor_area' => '25.00', 'altered' => 'no',
    ]);
    $zero = $this->post($url, ['employees' => '0'])->assertOk()->assertSee('₱162.34');
    expect($zero->viewData('calculatorResult')['total_minor'])->toBe(16_234);

    $municipality = 'preview-'.Str::lower((string) Str::ulid());
    $this->post(route('admin.permit-commissioning.rules.review'), [
        'municipality' => $municipality, 'rules' => $input['calculator_rules'],
    ])->assertSessionHasErrors('rules');
    expect(fn () => app(CommissioningRulePublication::class)->publish($municipality, $input['calculator_rules'], $admin->id))
        ->toThrow(ValidationException::class, 'preview only');
    foreach ($counts as $table => $count) {
        expect(DB::table($table)->count())->toBe($count);
    }
});

test('the assessment estimate itemizes charges and balances proposed receipt groups without creating financial records', function () {
    $role = Role::factory()->create(['permission_type' => 'custom', 'permissions' => ['permit-commissioning']]);
    $admin = Admin::factory()->create(['role_id' => $role->id, 'status' => true]);
    $draft = [
        'default' => ['authority' => 'Synthetic schedule', 'components' => [
            'permit' => ['office' => 'treasury', 'label' => 'Permit fee', 'outcome' => 'fixed', 'minor' => 50_000,
                'revenue_account' => 'Test revenue account', 'receipt_group' => 'Treasury fees', 'revision' => 'Sample revision'],
            'occupation' => ['office' => 'treasury', 'label' => 'Occupation fee', 'outcome' => 'per_employee', 'unit_minor' => 2500, 'receipt_group' => 'Treasury fees'],
            'business-tax' => ['office' => 'treasury', 'label' => 'Business tax', 'charge_type' => 'business_tax', 'outcome' => 'manual'],
            'engineering' => ['office' => 'engineering', 'label' => 'Site review', 'outcome' => 'no_charge', 'decision' => 'Site visit completed'],
        ]],
        'categories' => ['manufacturing' => ['components' => [
            'health' => ['office' => 'health', 'outcome' => 'area_band', 'bands' => [['min' => '0', 'max' => null, 'minor' => 15_000]]],
            'occupation' => ['office' => 'treasury', 'label' => 'Occupation fee', 'outcome' => 'per_employee', 'unit_minor' => 2500, 'receipt_group' => 'Treasury fees'],
        ]]],
        'skus' => ['MAYOR-MANUFACTURER-1' => ['category' => 'manufacturing']],
    ];
    $counts = collect(['orders', 'invoices', 'business_permit_assessments', 'business_permit_payment_requests', 'business_permit_receipts'])
        ->mapWithKeys(fn ($table) => [$table => DB::table($table)->count()]);
    $this->actingAs($admin, 'admin');
    $url = route('admin.permit-commissioning.fees.calculate');
    $input = ['sku' => 'MAYOR-MANUFACTURER-1', 'employees' => 4, 'floor_area' => '80.00', 'altered' => 'no'];
    $preview = $this->post($url, $input + ['calculator_rules' => json_encode($draft, JSON_THROW_ON_ERROR)])
        ->assertOk()->assertSee('Assessment estimate')->assertSee('Known subtotal')->assertSee('₱750.00')
        ->assertSee('₱600.00')->assertSee('Test revenue account')->assertSee('Sample revision')
        ->assertSee('Required evaluations and no-charge outcomes')->assertSee('Site visit completed');
    $result = $preview->viewData('calculatorResult');
    expect($result['total_minor'])->toBeNull()
        ->and($result['lines'])->toHaveCount(5)
        ->and($result['lines']['component:occupation']['source'])->toBe('Category: manufacturing')
        ->and($result['receipt_groups'])->toBe(['Treasury fees' => 60_000])
        ->and($result['unmapped_subtotal_minor'])->toBe(15_000);

    $draft['default']['components']['business-tax']['outcome'] = 'fixed';
    $draft['default']['components']['business-tax']['minor'] = 10_000;
    $draft['default']['components']['business-tax']['receipt_group'] = 'Tax collections';
    $draft['default']['components']['correction'] = ['office' => 'treasury', 'charge_type' => 'adjustment', 'outcome' => 'fixed', 'minor' => -500, 'receipt_group' => 'Treasury fees'];
    $draft['default']['components']['surcharge'] = ['office' => 'treasury', 'charge_type' => 'surcharge', 'outcome' => 'fixed', 'minor' => 200, 'receipt_group' => 'Treasury fees'];
    $draft['default']['components']['penalty'] = ['office' => 'treasury', 'charge_type' => 'penalty', 'outcome' => 'fixed', 'minor' => 300, 'receipt_group' => 'Treasury fees'];
    $resolved = $this->post($url, $input + ['calculator_rules' => json_encode($draft, JSON_THROW_ON_ERROR)])
        ->assertOk()->assertSee('Estimated total')->assertSee('₱850.00')->viewData('calculatorResult');
    expect($resolved['total_minor'])->toBe(85_000)
        ->and($resolved['receipt_groups'])->toBe(['Treasury fees' => 60_000, 'Tax collections' => 10_000])
        ->and(array_sum($resolved['receipt_groups']) + $resolved['unmapped_subtotal_minor'])->toBe(85_000);
    foreach ($counts as $table => $count) {
        expect(DB::table($table)->count())->toBe($count);
    }
});

test('the multi-business sample renders scoped estimates without writing financial records', function () {
    $admin = Admin::factory()->create(['status' => true]);
    $sample = Yaml::parseFile(config_path('permit-multi-lob-sample.yaml'));
    foreach (array_keys($sample['businesses']) as $sku) {
        Product::factory()->virtual()->create(['sku' => $sku]);
    }

    $counts = collect(['business_permit_assessments', 'orders', 'invoices', 'business_permit_payment_requests', 'business_permit_receipts'])
        ->mapWithKeys(fn ($table) => [$table => DB::table($table)->count()]);
    $url = route('admin.permit-commissioning.fees.calculate');
    $this->actingAs($admin, 'admin')->post($url, [
        'sample' => 'multi-lob', 'businesses' => array_keys($sample['businesses']), 'health_scenario' => 'fixed',
    ])->assertOk()->assertSee('₱4,975.00')->assertSee('Fresh Fish Retailer')->assertSee('Egg Dealer');
    foreach ($counts as $table => $count) {
        expect(DB::table($table)->count())->toBe($count);
    }
});
