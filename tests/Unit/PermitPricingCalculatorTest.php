<?php

use App\Domain\BusinessPermits\CommissioningRulePreview;
use App\Domain\BusinessPermits\PermitPricingCalculator;
use Symfony\Component\Yaml\Yaml;

dataset('development catalogue fee mapping', function () {
    $report = file(__DIR__.'/../../resources/catalog/development-mayor-permit-fee-mapping-review.md', FILE_IGNORE_NEW_LINES);
    foreach ($report as $row) {
        if (! str_starts_with($row, '| MAYOR-')) {
            continue;
        }
        [, $sku, , $price, $disposition] = array_map('trim', explode('|', $row));
        yield $sku => [$sku, $disposition === 'Mapped to preview' ? (int) str_replace([',', '.'], '', $price) : null];
    }
});

test('the development catalogue matches the separately recorded fee mapping', function (string $sku, ?int $expected) {
    $draft = Yaml::parseFile(__DIR__.'/../../resources/catalog/development-mayor-permit-fees-58-classifications.yaml');
    $result = (new PermitPricingCalculator(new CommissioningRulePreview))->calculate($draft, $sku, 1, '25.00', false);

    expect(array_keys($result['lines']))->toBe(['component:mayors-permit'])
        ->and($result['lines']['component:mayors-permit']['amount_minor'])->toBe($expected)
        ->and($result['lines']['component:mayors-permit']['source'])->toBe('SKU: '.$sku)
        ->and($result['total_minor'])->toBe($expected)
        ->and($result['status'])->toBe($expected === null ? 'review_required' : 'complete')
        ->and(array_column($result['tasks'], 'office'))->toBe($expected === null ? ['treasury'] : []);
})->with('development catalogue fee mapping');

function permitPricingDraft(): array
{
    return [
        'default' => ['authority' => 'Synthetic test authority', 'fees' => ['treasury' => ['outcome' => 'fixed', 'minor' => 4_000]]],
        'categories' => ['manufacturing' => [
            'fees' => ['engineering' => ['outcome' => 'no_charge'], 'treasury' => ['outcome' => 'fixed', 'minor' => 4_500]],
            'components' => [
                'employee' => ['office' => 'treasury', 'outcome' => 'per_employee', 'unit_minor' => 2_500],
                'floor-area' => ['office' => 'treasury', 'outcome' => 'area_band', 'bands' => [
                    ['min' => '0.00', 'max' => '100.00', 'minor' => 10_000],
                    ['min' => '100.01', 'max' => null, 'minor' => 15_000],
                ]],
            ],
        ]],
        'skus' => [
            'MAYOR-MANUFACTURER-1' => ['category' => 'manufacturing'],
            'MAYOR-MANUFACTURER-2' => [
                'category' => 'manufacturing', 'fees' => ['treasury' => ['outcome' => 'fixed', 'minor' => 5_000]],
                'exceptions' => ['site' => ['when' => 'premises_altered', 'office' => 'engineering', 'action' => 'Site visit']],
            ],
        ],
    ];
}

test('it calculates independent fee components, preserves sources and reports evaluation', function (
    ?int $employees, ?string $area, ?bool $altered, int $subtotal, ?int $employeeFee, ?int $areaFee,
    array $offices, string $status, ?int $total,
) {
    $calculator = new PermitPricingCalculator(new CommissioningRulePreview);
    $result = $calculator->calculate(permitPricingDraft(), 'MAYOR-MANUFACTURER-2', $employees, $area, $altered);

    expect(array_column($result['lines'], 'amount_minor'))->toBe([5_000, 0, $employeeFee, $areaFee])
        ->and(array_column($result['lines'], 'source'))->toBe(['SKU: MAYOR-MANUFACTURER-2', 'Category: manufacturing', 'Category: manufacturing', 'Category: manufacturing'])
        ->and(array_column($result['tasks'], 'office'))->toBe($offices)
        ->and($result['status'])->toBe($status)
        ->and($result['known_subtotal_minor'])->toBe($subtotal)
        ->and($result['total_minor'])->toBe($total);
    if ($areaFee !== null) {
        expect($result['lines']['component:floor-area']['band']['min'])->toBe($areaFee === 10_000 ? '0.00' : '100.01');
    }
})->with('permit pricing scenarios');

test('each catalogue SKU has an explicit coverage outcome', function (string $sku) {
    $result = (new PermitPricingCalculator(new CommissioningRulePreview))->calculate(permitPricingDraft(), $sku, 1, '25.00', false);
    $expected = ['MAYOR-MANUFACTURER-1' => 17_000, 'MAYOR-MANUFACTURER-2' => 17_500];

    expect($result['sku'])->toBe($sku)
        ->and($result['status'])->toBe(isset($expected[$sku]) ? 'complete' : 'rule_gap')
        ->and($result['total_minor'])->toBe($expected[$sku] ?? null);
})->with('permit catalogue skus');

test('an overlapping or uncovered band or invalid rate has no final total', function (string $secondMin, int $rate, string $message) {
    $draft = permitPricingDraft();
    $draft['categories']['manufacturing']['components']['employee']['unit_minor'] = $rate;
    $draft['categories']['manufacturing']['components']['floor-area']['bands'][1]['min'] = $secondMin;
    $result = (new PermitPricingCalculator(new CommissioningRulePreview))->calculate($draft, 'MAYOR-MANUFACTURER-1', 1, '100.01', false);

    expect($result['status'])->toBe('rule_gap')->and($result['total_minor'])->toBeNull()
        ->and(array_column($result['lines'], 'message'))->toContain($message);
})->with([
    'overlap' => ['100.00', 2_500, 'Floor-area bands overlap.'],
    'uncovered area' => ['100.02', 2_500, 'No fee band covers this floor area.'],
    'negative unit rate' => ['100.01', -1, 'Enter a positive fee per employee.'],
]);

test('a SKU can override a stable component and a manual determination stays unresolved', function () {
    $draft = permitPricingDraft();
    unset($draft['default']['fees'], $draft['categories']['manufacturing']['fees'], $draft['skus']['MAYOR-MANUFACTURER-2']['fees']);
    $draft['skus']['MAYOR-MANUFACTURER-2']['components']['employee'] = ['office' => 'treasury', 'outcome' => 'manual'];

    $result = (new PermitPricingCalculator(new CommissioningRulePreview))->calculate($draft, 'MAYOR-MANUFACTURER-2', 1, '25.00', false);

    expect(array_keys($result['lines']))->toBe(['component:employee', 'component:floor-area'])
        ->and($result['lines']['component:employee']['source'])->toBe('SKU: MAYOR-MANUFACTURER-2')
        ->and($result['tasks'])->toBe([['office' => 'treasury', 'action' => 'Determine fee', 'source' => 'SKU: MAYOR-MANUFACTURER-2']])
        ->and($result['known_subtotal_minor'])->toBe(10_000)
        ->and($result['status'])->toBe('review_required')
        ->and($result['total_minor'])->toBeNull();
});
