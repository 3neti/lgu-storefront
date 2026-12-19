<?php

namespace App\Domain\BusinessPermits;

use RuntimeException;
use Symfony\Component\Yaml\Yaml;

final class PermitWalkthroughActions
{
    public static function load(?string $file = null): array
    {
        $settings = Yaml::parseFile($file ?: base_path('tests/Fixtures/blank-store-commissioning/walkthrough.yaml'));
        $actions = $settings['actions'] ?? null;
        $allowed = ['catalogue', 'classifications', 'offices', 'staff', 'questions', 'fees', 'template',
            'definitions', 'staffing', 'storefront', 'review', 'assessment', 'inbox', 'treasury', 'release'];
        if (! is_array($actions) || array_diff(array_keys($actions), $allowed)
            || array_filter($actions, fn ($visible) => ! is_bool($visible))) {
            throw new RuntimeException('Walkthrough actions must use known keys and true or false values.');
        }

        return $actions;
    }
}
