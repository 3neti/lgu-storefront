<?php

use App\Domain\BusinessPermits\CommissioningRulePreview;

test('the commissioning draft inherits fees and only creates office work for a matching exception', function () {
    $draft = require __DIR__.'/../../config/permit-rule-preview.php';
    $draft['default']['authority'] = 'Synthetic test authority';
    $draft['categories']['manufacturing']['fees']['treasury'] = ['outcome' => 'fixed', 'minor' => 2000];
    $draft['skus']['MAYOR-MANUFACTURER-2']['fees']['treasury'] = ['outcome' => 'fixed', 'minor' => 2500];
    $preview = new CommissioningRulePreview;

    $ordinary = $preview->resolve($draft, 'MAYOR-MANUFACTURER-1', null);
    expect($ordinary['total_minor'])->toBe(2000)
        ->and($ordinary['fees']['engineering']['outcome'])->toBe('no_charge')
        ->and($ordinary['tasks'])->toBeEmpty();

    $missingAnswer = $preview->resolve($draft, 'MAYOR-MANUFACTURER-2', null);
    expect($missingAnswer['errors'])->toContain('Answer whether the premises have been altered.')
        ->and($missingAnswer['total_minor'])->toBeNull();

    $unchanged = $preview->resolve($draft, 'MAYOR-MANUFACTURER-2', false);
    expect($unchanged['total_minor'])->toBe(2500)
        ->and($unchanged['fees']['treasury']['source'])->toBe('SKU: MAYOR-MANUFACTURER-2');

    $altered = $preview->resolve($draft, 'MAYOR-MANUFACTURER-2', true);
    expect($altered['tasks'])->toBe([
        ['office' => 'engineering', 'action' => 'Site visit', 'source' => 'SKU: MAYOR-MANUFACTURER-2'],
    ])->and($altered['total_minor'])->toBeNull();
});
