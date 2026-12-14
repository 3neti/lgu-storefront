<?php

return [
    // Preview fixture only. These amounts and rules are not used for charging.
    'default' => ['fees' => ['treasury' => ['outcome' => 'fixed', 'minor' => 1234]]],
    'categories' => [
        'manufacturing' => ['fees' => ['engineering' => ['outcome' => 'no_charge']]],
    ],
    'skus' => [
        'MAYOR-MANUFACTURER-1' => ['category' => 'manufacturing'],
        'MAYOR-MANUFACTURER-2' => [
            'category' => 'manufacturing',
            'exceptions' => [
                'altered-premises' => ['when' => 'premises_altered', 'office' => 'engineering', 'action' => 'Site visit'],
            ],
        ],
    ],
];
