<?php

$sample = require __DIR__.'/../../config/permit-bpls-sample.php';

return [
    'total_minor' => $sample['total_minor'],
    'lines' => array_map(fn ($line) => $line['minor'], $sample['lines']),
];
