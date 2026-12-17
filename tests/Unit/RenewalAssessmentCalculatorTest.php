<?php

use App\Domain\BusinessPermits\RenewalAssessmentCalculator;
use Symfony\Component\Yaml\Yaml;

test('the historical Fresh Fish Retailer renewal reconciles the tax and all six fees to 14535 pesos', function () {
    $fixture = Yaml::parseFile(__DIR__.'/../Fixtures/renewal-fresh-fish.yaml');
    $result = (new RenewalAssessmentCalculator)->calculate(130_000_000, $fixture['schedule'], $fixture['other_fees']);

    expect($result['adopted_receipts_minor'])->toBe(130_000_000)
        ->and($result['currency'])->toBe('PHP')
        ->and($result['tax']['amount_minor'])->toBe(1_071_000)
        ->and($result['tax']['band']['min_minor'])->toBe(40_000_001)
        ->and($result['tax']['unrounded_minor'])->toBe('1071000')
        ->and($result['tax']['rounding'])->toBe('half_up')
        ->and(array_map(fn ($line) => $line['amount_minor'], $result['lines']))->toBe([
            'business-tax' => 1_071_000, 'health' => 10_000, 'laminated-id' => 2_500, 'mayors-permit' => 100_000,
            'occupation' => 10_000, 'solid-waste' => 250_000, 'weights-and-measures' => 10_000,
        ])
        ->and($result['total_minor'])->toBe(1_453_500);
});

dataset('fresh fish renewal thresholds', [
    'at the inclusive threshold' => [40_000_000, 0, 504_000],
    'one centavo above the threshold' => [40_000_001, 40_000_001, 504_000],
    'exact half centavo above the threshold' => [40_005_000, 40_000_001, 504_032],
]);

test('fresh fish uses the next centavo and rounds the complete tax line half up', function (int $receipts, int $bandMin, int $expected) {
    $fixture = Yaml::parseFile(__DIR__.'/../Fixtures/renewal-fresh-fish.yaml');
    $result = (new RenewalAssessmentCalculator)->calculate($receipts, $fixture['schedule']);

    expect($result['tax']['band']['min_minor'])->toBe($bandMin)
        ->and($result['total_minor'])->toBe($expected);
})->with('fresh fish renewal thresholds');

dataset('egg dealer fixed renewal bands', [
    [100, 100_000, 1_133], [100_001, 200_000, 2_076], [200_001, 300_000, 3_148],
    [300_001, 400_000, 4_532], [400_001, 500_000, 6_295], [500_001, 600_000, 7_645],
    [600_001, 700_000, 9_002], [700_001, 800_000, 11_645], [800_001, 1_000_000, 11_771],
    [1_000_001, 1_500_000, 13_848], [1_500_001, 2_000_000, 17_311], [2_000_001, 3_000_000, 20_773],
    [3_000_001, 4_000_000, 27_697], [4_000_001, 5_000_000, 41_545], [5_000_001, 7_500_000, 62_318],
    [7_500_001, 10_000_000, 83_090], [10_000_001, 15_000_000, 117_712], [15_000_001, 20_000_000, 152_333],
    [20_000_001, 30_000_000, 207_727], [30_000_001, 50_000_000, 276_969], [50_000_001, 75_000_000, 415_454],
    [75_000_001, 100_000_000, 553_938], [100_000_001, 200_000_000, 629_475],
]);

test('egg dealer selects the same fixed charge at each inclusive band endpoint', function (int $first, int $last, int $expected) {
    $schedule = Yaml::parseFile(__DIR__.'/../Fixtures/renewal-egg-dealer.yaml');
    $calculator = new RenewalAssessmentCalculator;

    foreach ([$first, $last] as $receipts) {
        $result = $calculator->calculate($receipts, $schedule);
        expect($result['tax']['band'])->toBe(['min_minor' => $first, 'max_minor' => $last, 'base_minor' => $expected])
            ->and($result['total_minor'])->toBe($expected);
    }
})->with('egg dealer fixed renewal bands');

dataset('egg dealer renewal formula tail', [
    'first centavo above the last fixed band' => [200_000_001, 629_475],
    'just below the half-centavo rounding point' => [200_039_999, 629_590],
    'half centavo rounds up' => [200_040_000, 629_591],
    'one hundred thousand pesos of excess' => [210_000_000, 658_350],
]);

test('egg dealer adds the exact percentage on excess to its fixed base', function (int $receipts, int $expected) {
    $schedule = Yaml::parseFile(__DIR__.'/../Fixtures/renewal-egg-dealer.yaml');
    $result = (new RenewalAssessmentCalculator)->calculate($receipts, $schedule);

    expect($result['tax']['band']['min_minor'])->toBe(200_000_001)
        ->and($result['tax']['band']['max_minor'])->toBeNull()
        ->and($result['total_minor'])->toBe($expected);
})->with('egg dealer renewal formula tail');

test('an uncovered input is not treated as zero tax and negative receipts are rejected', function () {
    $schedule = Yaml::parseFile(__DIR__.'/../Fixtures/renewal-egg-dealer.yaml');
    $calculator = new RenewalAssessmentCalculator;

    expect(fn () => $calculator->calculate(99, $schedule))->toThrow(DomainException::class, 'outside the renewal tax schedule')
        ->and(fn () => $calculator->calculate(-1, $schedule))->toThrow(InvalidArgumentException::class, 'non-negative centavos');
});

test('invalid tax bands and rounding fail even when the input falls in a valid earlier band', function () {
    $fixture = Yaml::parseFile(__DIR__.'/../Fixtures/renewal-fresh-fish.yaml');
    $calculator = new RenewalAssessmentCalculator;
    $schedule = $fixture['schedule'];
    foreach ([40_000_000, 40_000_002] as $start) {
        $invalid = $schedule;
        $invalid['bands'][1]['min_minor'] = $start;
        expect(fn () => $calculator->calculate(1, $invalid))->toThrow(InvalidArgumentException::class, 'no gaps or overlaps');
    }

    $invalid = $schedule;
    $invalid['bands'][1]['rate']['denominator'] = 0;
    expect(fn () => $calculator->calculate(1, $invalid))->toThrow(InvalidArgumentException::class, 'positive rational rate')
        ->and(fn () => $calculator->calculate(1, ['rounding' => 'unspecified'] + $schedule))
        ->toThrow(InvalidArgumentException::class, 'half-up rounding');

    $invalid = $schedule;
    unset($invalid['bands'][1]['rate']);
    $invalid['bands'][1]['formula'] = 'grossSales * 0.0063';
    expect(fn () => $calculator->calculate(1, $invalid))->toThrow(InvalidArgumentException::class, 'unsupported fields');
});
