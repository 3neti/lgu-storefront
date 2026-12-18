<?php

namespace App\Domain\BusinessPermits;

final class DemolitionPermits extends BuildingPermits
{
    public const SKU = 'SERVICE-DEMOLITION-PERMIT';

    public const NAME = 'Demolition Permit';

    public const SLUG = 'demolition-permit';

    public const REVISION_COLUMN = null;

    public const RULE_KIND = 'demolition_development';

    public const REVIEW_ACTION = 'Review demolition plans';

    public const DOCUMENTS = [
        'demolition_plan' => 'Demolition plan',
        'debris_management_plan' => 'Debris management plan',
        'proof_of_site_authority' => 'Proof of authority to build on the site',
    ];

    public const DEFAULT_DOCUMENTS = ['demolition_plan', 'debris_management_plan'];

    public const REQUIRED_PLAN = 'demolition_plan';
}
