<?php

namespace App\Domain\BusinessPermits;

final class ExcavationPermits extends BuildingPermits
{
    public const SKU = 'SERVICE-EXCAVATION-PERMIT';

    public const NAME = 'Excavation Permit';

    public const SLUG = 'excavation-permit';

    public const REVISION_COLUMN = 'excavation_revision_id';

    public const RULE_KIND = 'excavation_development';

    public const DOCUMENTS = [
        'excavation_plan' => 'Excavation plan',
        'site_restoration_plan' => 'Site restoration plan',
        'proof_of_site_authority' => 'Proof of authority to build on the site',
    ];

    public const DEFAULT_DOCUMENTS = ['excavation_plan', 'site_restoration_plan'];

    public const REVIEW_ACTION = 'Review excavation plans';

    public const REQUIRED_PLAN = 'excavation_plan';
}
