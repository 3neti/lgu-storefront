<?php

namespace App\Domain\BusinessPermits;

use RuntimeException;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

/** Validates draft definitions; this class does not publish or execute workflows. */
class ConfigurableWorkflowDefinition
{
    private const ACTIONS = [
        'review_application', 'route_offices', 'collect_office_orders', 'prepare_assessment',
        'verify_assessment', 'approve_assessment', 'collect_payment', 'record_official_receipt',
        'certify_office_work', 'issue_permit', 'amend_application', 'record_collection',
        'authorize_permit', 'release_permit', 'complete',
    ];

    private const ASSIGNMENTS = ['applicant', 'bplo', 'routed_offices', 'assessor', 'verifier', 'treasurer', 'treasury', 'permit_officer', 'system'];

    public const WORKFLOWS = ['staff_permit', 'office_permit', 'instant_permit'];

    public const MAX_VERSION = 4294967295;

    private const STEP_ID = '^[a-z][a-z0-9_]{0,63}$';

    /** An outcome names one registered guard, with the actions from which it may run. */
    private const GUARDED_OUTCOMES = [
        'document_requested' => ['open_document_request', ['collect_office_orders']],
        'document_replaced' => ['replacement_pdf_saved', ['collect_office_orders']],
        'payment_reconciliation_started' => ['issued_payment_on_hold', ['collect_payment']],
        'payment_closed_unpaid' => ['provider_closed_unpaid', ['collect_payment']],
        'superseded_for_document_correction' => ['approval_superseded_safely', ['collect_payment']],
        'treasury_correction_opened' => ['unreconciled_treasury_correction', ['certify_office_work', 'authorize_permit']],
        'treasury_correction_reconciled' => ['reconciled_treasury_correction', ['certify_office_work', 'authorize_permit']],
    ];

    public function editorSchema(): array
    {
        $stepId = ['type' => 'string', 'pattern' => self::STEP_ID];

        return [
            'type' => 'object',
            'additionalProperties' => false,
            'required' => ['workflow', 'version', 'start', 'steps'],
            'properties' => [
                'workflow' => ['description' => 'Select the workflow profile.', 'enum' => self::WORKFLOWS],
                'version' => ['description' => 'Increase this number to create a new version.', 'type' => 'integer', 'minimum' => 1, 'maximum' => self::MAX_VERSION],
                'start' => ['description' => 'ID of the first step.', ...$stepId],
                'steps' => [
                    'description' => 'Each key is a step ID.',
                    'type' => 'object',
                    'minProperties' => 1,
                    'propertyNames' => $stepId,
                    'additionalProperties' => [
                        'type' => 'object',
                        'additionalProperties' => false,
                        'required' => ['action', 'assigned_to', 'transitions'],
                        'properties' => [
                            'action' => ['description' => 'Operation the permit workflow performs.', 'enum' => self::ACTIONS],
                            'assigned_to' => ['description' => 'Role responsible for this step.', 'enum' => self::ASSIGNMENTS],
                            'guarded_transitions' => [
                                'description' => 'Optional correction and hold outcomes. Each requires evidence from its registered application guard.',
                                'type' => 'object',
                                'additionalProperties' => false,
                                'properties' => array_map(fn ($contract) => [
                                    'type' => 'object', 'required' => ['target', 'guard'], 'additionalProperties' => false,
                                    'properties' => ['target' => $stepId, 'guard' => ['enum' => [$contract[0]]]],
                                ], self::GUARDED_OUTCOMES),
                            ],
                            'transitions' => [
                                'description' => 'Map each outcome to the ID of its next step. Use an empty mapping for completion.',
                                'type' => 'object',
                                'propertyNames' => $stepId,
                                'additionalProperties' => $stepId,
                            ],
                        ],
                    ],
                ],
            ],
        ];
    }

    /** @return array<string, mixed> */
    public function validatePinned(string $yaml, string $expectedHash): array
    {
        if (! preg_match('/\A[a-f0-9]{64}\z/', $expectedHash) || ! hash_equals($expectedHash, hash('sha256', $yaml))) {
            throw new RuntimeException('The workflow definition does not match its pinned hash.');
        }

        return $this->validate($yaml);
    }

    /** @return array<string, mixed> */
    public function validate(string $yaml): array
    {
        if (strlen($yaml) > 65536) {
            throw new RuntimeException('The workflow definition is too large.');
        }

        try {
            $definition = Yaml::parse($yaml);
        } catch (ParseException $exception) {
            throw new RuntimeException('Invalid workflow YAML.', previous: $exception);
        }

        if (! is_array($definition) || array_diff(array_keys($definition), ['workflow', 'version', 'start', 'steps'])
            || ! is_string($definition['workflow'] ?? null) || ! preg_match('/\A[a-z][a-z0-9_]{0,63}\z/', $definition['workflow'])
            || ! is_int($definition['version'] ?? null) || $definition['version'] < 1
            || ! is_string($definition['start'] ?? null) || ! is_array($definition['steps'] ?? null) || ! $definition['steps'] || array_is_list($definition['steps'])) {
            throw new RuntimeException('Invalid workflow metadata.');
        }

        $steps = $definition['steps'];
        if (! isset($steps[$definition['start']])) {
            throw new RuntimeException('The starting step is missing.');
        }

        $guarded = array_column($steps, 'guarded_transitions') !== [];
        foreach ($steps as $id => $step) {
            if (! is_string($id) || ! preg_match('/\A[a-z][a-z0-9_]{0,63}\z/', $id) || ! is_array($step)
                || array_diff(array_keys($step), ['action', 'assigned_to', 'transitions', 'guarded_transitions'])
                || ! in_array($step['action'] ?? null, self::ACTIONS, true)
                || ! in_array($step['assigned_to'] ?? null, self::ASSIGNMENTS, true)
                || ! is_array($step['transitions'] ?? null)
                || (array_key_exists('guarded_transitions', $step) && ! is_array($step['guarded_transitions']))) {
                throw new RuntimeException('Invalid workflow step.');
            }
            if (($step['action'] === 'complete') !== ($step['transitions'] === [])) {
                throw new RuntimeException('Only completion steps may have no transitions.');
            }
            foreach ($step['transitions'] as $event => $target) {
                if (! is_string($event) || ! preg_match('/\A[a-z][a-z0-9_]{0,63}\z/', $event) || ! is_string($target) || ! isset($steps[$target])) {
                    throw new RuntimeException('Invalid workflow transition.');
                }
            }
            $guards = $step['guarded_transitions'] ?? [];
            if (! is_array($guards) || ($guards && $definition['workflow'] !== 'office_permit')) {
                throw new RuntimeException('Guarded transitions are supported by office permit workflows.');
            }
            if ($guarded) {
                $expected = array_filter(self::GUARDED_OUTCOMES, fn ($contract) => in_array($step['action'], $contract[1], true));
                if (array_diff_key($expected, $guards)) {
                    throw new RuntimeException('The step is missing required correction or hold transitions.');
                }
            }
            foreach ($guards as $outcome => $transition) {
                $contract = self::GUARDED_OUTCOMES[$outcome] ?? null;
                $target = $outcome === 'superseded_for_document_correction'
                    ? $this->engineeringStep($definition)
                    : $id;
                if (! $contract || ! is_array($transition) || array_diff(array_keys($transition), ['target', 'guard'])
                    || ! in_array($step['action'], $contract[1], true) || isset($step['transitions'][$outcome])
                    || ($transition['guard'] ?? null) !== $contract[0] || ($transition['target'] ?? null) !== $target
                    || ! isset($steps[$target]) || ($outcome === 'superseded_for_document_correction'
                        && $steps[$target]['action'] !== 'collect_office_orders')) {
                    throw new RuntimeException('Invalid guarded workflow transition.');
                }
            }
        }

        $reachable = [$definition['start'] => true];
        do {
            $count = count($reachable);
            foreach (array_keys($reachable) as $id) {
                foreach ($steps[$id]['transitions'] as $target) {
                    $reachable[$target] = true;
                }
            }
        } while ($count !== count($reachable));
        if (count($reachable) !== count($steps)) {
            throw new RuntimeException('The workflow contains unreachable steps.');
        }

        $canComplete = [];
        foreach ($steps as $id => $step) {
            if ($step['action'] === 'complete') {
                $canComplete[$id] = true;
            }
        }
        do {
            $count = count($canComplete);
            foreach ($steps as $id => $step) {
                foreach ($step['transitions'] as $target) {
                    if (isset($canComplete[$target])) {
                        $canComplete[$id] = true;
                    }
                }
            }
        } while ($count !== count($canComplete));
        if (count($canComplete) !== count($steps)) {
            throw new RuntimeException('Every step must have a path to completion.');
        }

        return $definition;
    }

    public function engineeringStep(array $definition): ?string
    {
        $steps = $definition['steps'];
        $routing = $steps[$definition['start']]['transitions']['approved'] ?? null;
        if (($steps[$routing]['action'] ?? null) !== 'route_offices') {
            return null;
        }

        return $steps[$routing]['transitions']['routed'] ?? null;
    }
}
