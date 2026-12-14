<?php

return [
    // For an authorized fixed-fee SKU, select the published instant-permit.v2.yaml
    // definition and set system_actor to municipal-permit-system in its policy.
    'instant' => [],
    'rule_revision_id' => env('PERMIT_RULE_REVISION_ID'),
    'rule_office_definition_id' => env('PERMIT_RULE_OFFICE_DEFINITION_ID'),
    'staff_definition_id' => env('PERMIT_STAFF_WORKFLOW_DEFINITION_ID'),
];
