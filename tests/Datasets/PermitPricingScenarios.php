<?php

dataset('permit pricing scenarios', [
    'one employee at the upper edge' => [1, '100.00', false, 17_500, 2_500, 10_000, [], 'complete', 17_500],
    'two employees above the edge' => [2, '100.01', false, 25_000, 5_000, 15_000, [], 'complete', 25_000],
    'explicit zero employees below the edge' => [0, '99.99', false, 15_000, 0, 10_000, [], 'complete', 15_000],
    'missing employees' => [null, '100.00', false, 15_000, null, 10_000, [], 'missing_input', null],
    'missing area' => [1, null, false, 7_500, 2_500, null, [], 'missing_input', null],
    'nonpositive area' => [1, '0.00', false, 7_500, 2_500, null, [], 'missing_input', null],
    'invalid area precision' => [1, '100.001', false, 7_500, 2_500, null, [], 'missing_input', null],
    'site visit with no additional charge' => [1, '100.00', true, 17_500, 2_500, 10_000, ['engineering'], 'review_required', null],
    'missing premises answer' => [1, '100.00', null, 17_500, 2_500, 10_000, [], 'missing_input', null],
]);

dataset('permit catalogue skus', function (): iterable {
    $file = new ZipArchive;
    if ($file->open(__DIR__.'/../../resources/catalog/mayor-permit-fees.xlsx') !== true) {
        throw new RuntimeException('The Mayor’s Permit workbook fixture is unavailable.');
    }
    $sheet = $file->getFromName('xl/worksheets/sheet1.xml');
    $file->close();
    preg_match_all('/\bMAYOR-[A-Z0-9-]+\b/', $sheet, $matches);
    $skus = array_unique($matches[0]);
    if ($skus === []) {
        throw new RuntimeException('The workbook fixture contains no permit SKUs.');
    }
    sort($skus);
    foreach ($skus as $sku) {
        yield $sku => [$sku];
    }
});
