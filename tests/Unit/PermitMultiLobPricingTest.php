<?php

use App\Domain\BusinessPermits\CommissioningRulePreview;
use App\Domain\BusinessPermits\PermitPricingCalculator;
use Symfony\Component\Yaml\Yaml;

dataset('multi-LOB assessment scenarios', [
    'fresh fish' => [['SAMPLE-LOB-FRESH-FISH'], 1, '25.00', 'fixed', 2500, 10_000, 397_500, 'complete'],
    'egg dealer' => [['SAMPLE-LOB-EGG-DEALER'], 1, '25.00', 'fixed', 2500, 10_000, 397_500, 'complete'],
    'both activities' => [['SAMPLE-LOB-FRESH-FISH', 'SAMPLE-LOB-EGG-DEALER'], 1, '25.00', 'fixed', 2500, 10_000, 497_500, 'complete'],
    'two employees' => [['SAMPLE-LOB-FRESH-FISH', 'SAMPLE-LOB-EGG-DEALER'], 2, '25.00', 'fixed', 5000, 10_000, 500_000, 'complete'],
    'area at threshold' => [['SAMPLE-LOB-FRESH-FISH', 'SAMPLE-LOB-EGG-DEALER'], 1, '100.00', 'area', 2500, 10_000, 497_500, 'complete'],
    'area above threshold' => [['SAMPLE-LOB-FRESH-FISH', 'SAMPLE-LOB-EGG-DEALER'], 1, '100.01', 'area', 2500, 15_000, 502_500, 'complete'],
    'pending Health determination' => [['SAMPLE-LOB-FRESH-FISH', 'SAMPLE-LOB-EGG-DEALER'], 1, '25.00', 'pending', 2500, null, 487_500, 'review_required'],
]);

test('the sample itemizes each scoped charge exactly once', function (array $skus, int $employees, string $area, string $health, int $laminated, ?int $healthAmount, int $subtotal, string $status) {
    $sample = Yaml::parseFile(__DIR__.'/../../config/permit-multi-lob-sample.yaml');
    $draft = $sample['rules'];
    $draft['default']['components']['health'] = $sample['health_scenarios'][$health]['rule'] + $draft['default']['components']['health'];
    $result = (new PermitPricingCalculator(new CommissioningRulePreview))->calculateForBusinesses($draft, $skus, $employees, $area, false);
    $lines = [
        'component:engineering' => 15_000, 'component:health' => $healthAmount, 'component:solid-waste' => 250_000,
        'component:weights' => 10_000, 'component:laminated-id' => $laminated, 'component:occupation' => 10_000,
    ];
    foreach ($skus as $sku) {
        $id = 'component:mayors-permit@'.$sku;
        $lines[$id] = 100_000;
        expect($result['lines'][$id]['business_sku'])->toBe($sku);
    }
    expect(collect($result['lines'])->map(fn ($line) => $line['amount_minor'])->sortKeys()->all())->toBe(collect($lines)->sortKeys()->all())
        ->and($result['status'])->toBe($status)
        ->and($result['known_subtotal_minor'])->toBe($subtotal)
        ->and($result['total_minor'])->toBe($status === 'complete' ? $subtotal : null);
    expect($result['tasks'])->toHaveCount($health === 'pending' ? 1 : 0);
})->with('multi-LOB assessment scenarios');

test('conflicting shared rules withhold the total and exclude the disputed amount', function () {
    $draft = Yaml::parseFile(__DIR__.'/../../config/permit-multi-lob-sample.yaml')['rules'];
    $draft['skus']['SAMPLE-LOB-EGG-DEALER']['components']['health'] = array_replace(
        $draft['default']['components']['health'], ['minor' => 12_000],
    );
    $result = (new PermitPricingCalculator(new CommissioningRulePreview))->calculateForBusinesses(
        $draft, ['SAMPLE-LOB-FRESH-FISH', 'SAMPLE-LOB-EGG-DEALER'], 1, '25.00', false,
    );
    expect($result['status'])->toBe('rule_gap')
        ->and($result['total_minor'])->toBeNull()
        ->and($result['known_subtotal_minor'])->toBe(487_500)
        ->and($result['lines'])->not->toHaveKey('component:health')
        ->and($result['issues'])->toContain('Conflicting shared rule for Health certificate. Review the selected activities.');
});
