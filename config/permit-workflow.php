<?php

return [
    // For an authorized fixed-fee SKU, select the published instant-permit.v2.yaml
    // definition and set system_actor to municipal-permit-system in its policy.
    'instant' => [],
    'staff_definition_id' => env('PERMIT_STAFF_WORKFLOW_DEFINITION_ID'),
];
