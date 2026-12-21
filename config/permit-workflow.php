<?php

return [
    // For an authorized fixed-fee SKU, select the published instant-permit.v2.yaml
    // definition and set system_actor to municipal-permit-system in its policy.
    'instant' => [],
    'walkthrough_hosted' => env('PERMIT_WALKTHROUGH_HOSTED', false),
    'walkthrough_chromium' => env('PERMIT_WALKTHROUGH_CHROMIUM', env('PUPPETEER_EXECUTABLE_PATH')),
    'walkthrough_scripts' => [
        'companion.yaml' => 'Standard staff-reviewed walkthrough',
        'companion-325.yaml' => 'Split-receipt walkthrough',
    ],
    'walkthrough_descriptions' => [
        'companion.yaml' => 'Sample total ₱300.00 with one General official receipt.',
        'companion-325.yaml' => 'Sample total ₱325.00 with separate Engineering and Treasury official receipts.',
    ],
    'walkthrough_draft' => env('PERMIT_COMPANION_DRAFT'),
    'walkthrough_script' => env('PERMIT_COMPANION_SCRIPT', 'companion.yaml'),
    'walkthrough_preview' => env('PERMIT_WALKTHROUGH_PREVIEW', false),
    'walkthrough_actions_file' => env('PERMIT_WALKTHROUGH_ACTIONS'),
    'simulation' => [
        'enabled' => env('PERMIT_LOCAL_SIMULATION', false),
        'revision_id' => env('PERMIT_LOCAL_SIMULATION_REVISION'),
        'instant_definition_id' => env('PERMIT_LOCAL_SIMULATION_DEFINITION'),
        'renewal_inquiry' => env('PERMIT_LOCAL_SIMULATION_RENEWAL_INQUIRY', 'confirmed'),
        'renewal_assessment_id' => env('PERMIT_LOCAL_SIMULATION_RENEWAL_ASSESSMENT'),
        'staff_customer_id' => env('PERMIT_LOCAL_SIMULATION_STAFF_CUSTOMER'),
        'staff_definition_id' => env('PERMIT_LOCAL_SIMULATION_STAFF_DEFINITION'),
    ],
    'fixed_business_revision_id' => env('PERMIT_FIXED_BUSINESS_REVISION_ID'),
    'renewal_revision_id' => env('PERMIT_DEVELOPMENT_RENEWAL_REVISION_ID'),
    'rule_revision_id' => env('PERMIT_RULE_REVISION_ID'),
    'rule_office_definition_id' => env('PERMIT_RULE_OFFICE_DEFINITION_ID'),
    'staff_definition_id' => env('PERMIT_STAFF_WORKFLOW_DEFINITION_ID'),
];
