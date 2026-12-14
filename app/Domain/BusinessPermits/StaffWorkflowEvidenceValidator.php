<?php

namespace App\Domain\BusinessPermits;

use RuntimeException;

/** Checks draft paths against the fixed staff lifecycle; it does not publish or execute them. */
class StaffWorkflowEvidenceValidator
{
    /** Required evidence mask, assignment, and outcome-to-evidence mask. */
    private const CONTRACTS = [
        'review_application' => [0, 'bplo', ['approved' => 1, 'changes_requested' => 0]],
        'amend_application' => [0, 'applicant', ['resubmitted' => 0]],
        'prepare_assessment' => [1, 'assessor', ['submitted' => 2]],
        'verify_assessment' => [3, 'verifier', ['verified' => 4]],
        'approve_assessment' => [7, 'treasurer', ['approved' => 8]],
        'collect_payment' => [15, 'applicant', ['confirmed' => 16]],
        'record_collection' => [31, 'treasury', ['recorded' => 32]],
        'record_official_receipt' => [63, 'treasury', ['recorded' => 64]],
        'authorize_permit' => [127, 'permit_officer', ['authorized' => 128]],
        'issue_permit' => [255, 'permit_officer', ['issued' => 256]],
        'release_permit' => [511, 'permit_officer', ['released' => 512]],
        'route_offices' => [1, 'bplo', ['routed' => 1024]],
        'collect_office_orders' => [1025, 'routed_offices', ['completed' => 2048]],
        'certify_office_work' => [3199, 'routed_offices', ['certified' => 4096]],
        'complete' => [1023, 'system', []],
    ];

    public function __construct(private ConfigurableWorkflowDefinition $definitions) {}

    /** @return array<string, mixed> */
    public function validate(string $yaml): array
    {
        $definition = $this->definitions->validate($yaml);
        if (count($definition['steps']) > 128) {
            throw new RuntimeException('Workflow contains too many steps.');
        }
        $officeProfile = array_intersect(['route_offices', 'collect_office_orders', 'certify_office_work'], array_column($definition['steps'], 'action')) !== [];
        $pending = [[$definition['start'], 0]];
        $visited = [];
        while ($pending !== []) {
            [$id, $evidence] = array_pop($pending);
            $key = $id.':'.$evidence;
            if (isset($visited[$key])) {
                continue;
            }
            $visited[$key] = true;
            $step = $definition['steps'][$id];
            $contract = self::CONTRACTS[$step['action']] ?? null;
            if ($officeProfile && $contract && $contract[0] >= 1 && $contract[0] <= 1023 && $step['action'] !== 'route_offices') {
                $contract[0] |= 3072;
                if ($contract[0] >= 3199) {
                    $contract[0] |= 4096;
                }
            }
            if ($contract && $definition['workflow'] === 'instant_permit' && $definition['version'] >= 2 && $step['action'] !== 'amend_application') {
                $contract[1] = 'system';
            }
            if ($contract === null || $step['assigned_to'] !== $contract[1] || $evidence !== $contract[0]) {
                throw new RuntimeException('Workflow action is unavailable, incorrectly assigned, or missing required evidence.');
            }
            if (array_diff_key($contract[2], $step['transitions'])) {
                throw new RuntimeException('Workflow action is missing a required outcome.');
            }
            foreach ($step['transitions'] as $outcome => $target) {
                if (! array_key_exists($outcome, $contract[2])) {
                    throw new RuntimeException('Workflow action has an unsupported outcome.');
                }
                $next = $step['action'] === 'amend_application' || ($step['action'] === 'review_application' && $outcome === 'changes_requested') ? 0 : $evidence;
                $pending[] = [$target, $next | $contract[2][$outcome]];
            }
        }

        return $definition;
    }
}
