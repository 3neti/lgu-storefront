<?php

use App\Domain\BusinessPermits\PermitFeePreviewDraft;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Yaml\Yaml;
use Tests\TestCase;
use Webkul\Product\Helpers\Indexers\Flat;
use Webkul\Product\Models\Product;
use Webkul\Product\Repositories\ProductRepository;
use Webkul\User\Models\Admin;

uses(TestCase::class);

beforeEach(function () {
    $csv = fopen(__DIR__.'/../Fixtures/lob-catalogue.csv', 'r');
    $columns = fgetcsv($csv, escape: '');
    $products = app(ProductRepository::class);
    while (($values = fgetcsv($csv, escape: '')) !== false) {
        $row = array_combine($columns, $values);
        $product = $products->findOneWhere(['sku' => $row['sku']]) ?? $products->create([
            'sku' => $row['sku'], 'type' => $row['type'],
            'attribute_family_id' => DB::table('attribute_families')->where('code', $row['attribute_family_code'])->value('id'),
        ]);
        $products->update($row, $product->id, ['name', 'status', 'visible_individually', 'price', 'url_key']);
        app(Flat::class)->refresh($product->fresh());
    }
    fclose($csv);
    DB::table('permit_offices')->insert(['municipality_key' => 'test-fee-catalogue', 'code' => 'treasury', 'name' => 'Treasury']);
    $this->actingAs(Admin::factory()->create(['status' => true]), 'admin');
});

dataset('persisted LOB fee scenarios', [
    'fresh fish' => [['MAYOR-FRESH-FISH-RETAILER'], 102_500],
    'egg dealer' => [['MAYOR-EGG-DEALER'], 102_500],
    'combined' => [['MAYOR-FRESH-FISH-RETAILER', 'MAYOR-EGG-DEALER'], 202_500],
]);

test('saved preview calculates from imported catalogue records and a persisted draft', function (array $skus, int $expected) {
    $url = route('admin.permit-commissioning.fees.calculate');
    $payload = [
        'sample' => 'saved-fees', 'intent' => 'import', 'municipality' => 'test-fee-catalogue',
        'draft_name' => 'LOB fixture', 'draft_yaml' => file_get_contents(__DIR__.'/../Fixtures/lob-fees.yaml'),
    ];
    $this->post($url, $payload)->assertOk()->assertSee('Saved for preview');
    $this->post($url, $payload)->assertOk();
    $draft = PermitFeePreviewDraft::where('municipality_key', 'test-fee-catalogue')->sole();
    $businesses = Product::whereIn('sku', $skus)->orderBy('sku')->pluck('sku')->all();
    expect($businesses)->toHaveCount(count($skus));
    $response = $this->post($url, ['sample' => 'saved-fees', 'fee_draft' => $draft->id, 'businesses' => $businesses])->assertOk();
    $result = $response->viewData('savedFeeResult');
    expect($result['total_minor'])->toBe($expected)
        ->and(array_column($result['lines'], 'amount_minor'))->toBe([2500, ...array_fill(0, count($skus), 100_000)])
        ->and($draft->fresh()->document())->toBe(Yaml::parse($payload['draft_yaml']));
    expect(DB::table('permit_rule_revisions')->where('municipality_key', 'test-fee-catalogue')->exists())->toBeFalse();
})->with('persisted LOB fee scenarios');

test('the saved preview rejects unknown SKU imports and holds incomplete or unmapped charges', function () {
    $url = route('admin.permit-commissioning.fees.calculate');
    $yaml = file_get_contents(__DIR__.'/../Fixtures/lob-fees.yaml');
    $payload = ['sample' => 'saved-fees', 'intent' => 'import', 'municipality' => 'test-fee-catalogue', 'draft_name' => 'Pending fixture'];
    $this->post($url, $payload + ['draft_yaml' => str_replace('MAYOR-EGG-DEALER', 'MAYOR-DOES-NOT-EXIST', $yaml)])
        ->assertSessionHasErrors('draft_yaml');

    $draft = Yaml::parse($yaml);
    unset($draft['skus']['MAYOR-EGG-DEALER']);
    $draft['default']['components']['laminated-id']['outcome'] = 'manual';
    $this->post($url, $payload + ['draft_yaml' => Yaml::dump($draft, 8)])->assertOk();
    $saved = PermitFeePreviewDraft::where('municipality_key', 'test-fee-catalogue')->sole();

    $result = $this->post($url, ['sample' => 'saved-fees', 'fee_draft' => $saved->id, 'businesses' => ['MAYOR-FRESH-FISH-RETAILER']])
        ->assertOk()->viewData('savedFeeResult');
    expect($result['status'])->toBe('review_required')->and($result['known_subtotal_minor'])->toBe(100_000)->and($result['total_minor'])->toBeNull();

    $result = $this->post($url, ['sample' => 'saved-fees', 'fee_draft' => $saved->id, 'businesses' => ['MAYOR-EGG-DEALER']])
        ->assertOk()->viewData('savedFeeResult');
    expect($result['status'])->toBe('rule_gap')->and($result['total_minor'])->toBeNull();
});
