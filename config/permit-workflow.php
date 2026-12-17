<?php

return [
    // For an authorized fixed-fee SKU, select the published instant-permit.v2.yaml
    // definition and set system_actor to municipal-permit-system in its policy.
    'instant' => [],
    'simulation' => [
        'enabled' => env('PERMIT_LOCAL_SIMULATION', false),
        'revision_id' => env('PERMIT_LOCAL_SIMULATION_REVISION'),
        'instant_definition_id' => env('PERMIT_LOCAL_SIMULATION_DEFINITION'),
        'staff_customer_id' => env('PERMIT_LOCAL_SIMULATION_STAFF_CUSTOMER'),
        'staff_definition_id' => env('PERMIT_LOCAL_SIMULATION_STAFF_DEFINITION'),
    ],
    'fixed_business_revision_id' => env('PERMIT_FIXED_BUSINESS_REVISION_ID'),
    'development_measured_fee_sku' => env('PERMIT_DEVELOPMENT_MEASURED_FEE_SKU'),
    'rule_revision_id' => env('PERMIT_RULE_REVISION_ID'),
    'rule_office_definition_id' => env('PERMIT_RULE_OFFICE_DEFINITION_ID'),
    'staff_definition_id' => env('PERMIT_STAFF_WORKFLOW_DEFINITION_ID'),
];
