<?php

namespace App\Domain\BusinessPermits;

final class PermitPricingCalculator
{
    public const CHARGE_TYPES = ['fee', 'business_tax', 'surcharge', 'penalty', 'adjustment'];

    public function __construct(private CommissioningRulePreview $preview) {}

    public function calculate(array $draft, string $sku, ?int $employees = null, ?string $area = null, ?bool $altered = null): array
    {
        if (! isset($draft['skus'][$sku])) {
            return $this->gap($sku, 'This classification has no commissioning rules.');
        }
        $category = $draft['skus'][$sku]['category'] ?? '';
        if (! isset($draft['categories'][$category])) {
            return $this->gap($sku, 'This classification needs a commissioning category.');
        }

        $components = [];
        foreach ([
            'Municipality' => $draft['default'],
            'Category: '.$category => $draft['categories'][$category],
            'SKU: '.$sku => $draft['skus'][$sku],
        ] as $source => $layer) {
            foreach ($layer['components'] ?? [] as $id => $component) {
                $components[$id] = $component + ['source' => $source];
            }
        }

        $effective = $this->preview->resolve($draft, $sku, $altered, allowEmptyFees: $components !== []);
        $lines = [];
        foreach ($effective['fees'] as $office => $fee) {
            $lines['fee:'.$office] = ['office' => $office, 'label' => ucfirst($office)] + $fee;
        }
        foreach ($components as $id => $component) {
            $lines['component:'.$id] = $component + ['label' => $id];
        }

        $tasks = $effective['tasks'];
        $issues = $effective['errors'];
        $missing = $effective['question_required'] && $altered === null;
        $invalid = array_diff($issues, ['Answer whether the premises have been altered.']) !== [];
        foreach ($lines as $id => $line) {
            $result = $this->price($line, $employees, $area);
            $lines[$id] = $result + [
                'id' => $id, 'charge_type' => $line['charge_type'] ?? 'fee',
                'scope' => $line['scope'] ?? 'per_application', 'authority' => $effective['authority'],
                'rule' => array_diff_key($line, ['source' => true]),
            ] + array_intersect_key($line, array_flip(['office', 'label', 'source', 'outcome', 'revenue_account', 'receipt_group', 'revision', 'decision']));
            $missing = $missing || $result['status'] === 'missing_input';
            $invalid = $invalid || $result['status'] === 'rule_gap';
            if ($result['status'] === 'review_required' && str_starts_with($id, 'component:')) {
                $tasks[] = ['office' => $line['office'], 'action' => 'Determine fee', 'source' => $line['source']];
            }
        }

        return $this->summarize($sku, $lines, $tasks, $issues, $effective['authority'], $missing, $invalid);
    }

    public function calculateForBusinesses(array $draft, array $skus, ?int $employees = null, ?string $area = null, ?bool $altered = null): array
    {
        if ($skus === []) {
            return $this->gap('', 'Select at least one line of business.');
        }

        $lines = $tasks = $issues = $conflicts = $scopes = $chargeKeys = [];
        $missing = $invalid = false;
        foreach (array_unique($skus) as $sku) {
            $result = $this->calculate($draft, $sku, $employees, $area, $altered);
            $missing = $missing || $result['status'] === 'missing_input';
            $invalid = $invalid || $result['status'] === 'rule_gap';
            $issues = [...$issues, ...$result['issues']];
            foreach ($result['tasks'] as $task) {
                $tasks[json_encode($task, JSON_THROW_ON_ERROR)] = $task;
            }
            foreach ($result['lines'] as $id => $line) {
                $scopes[$id] ??= $line['scope'];
                if ($scopes[$id] !== $line['scope']) {
                    $conflicts[$id] = 'Conflicting scope for '.$line['label'].'. Review the selected activities.';
                }
                if ($line['scope'] === 'per_lob') {
                    $key = $id.'@'.$sku;
                    $chargeKeys[$id][] = $key;
                    $lines[$key] = array_replace($line, ['id' => $key, 'business_sku' => $sku]);

                    continue;
                }
                $chargeKeys[$id][] = $id;
                if (isset($lines[$id]) && ($lines[$id]['rule'] != $line['rule'] || $lines[$id]['authority'] !== $line['authority'])) {
                    $conflicts[$id] = 'Conflicting shared rule for '.$line['label'].'. Review the selected activities.';
                }
                $lines[$id] ??= $line;
            }
        }

        foreach (array_keys($conflicts) as $id) {
            $lines = array_diff_key($lines, array_flip($chargeKeys[$id]));
        }

        return $this->summarize(
            implode(', ', array_unique($skus)), $lines, array_values($tasks),
            array_values(array_unique([...$issues, ...array_values($conflicts)])), null, $missing, $invalid || $conflicts !== [],
        );
    }

    private function summarize(string $sku, array $lines, array $tasks, array $issues, ?string $authority, bool $missing, bool $invalid): array
    {
        $subtotal = $unmappedSubtotal = $unmappedCount = 0;
        $receiptGroups = [];
        foreach ($lines as $line) {
            $amount = $line['amount_minor'] ?? 0;
            $subtotal += $amount;
            if ($amount === 0) {
                continue;
            }

            $group = trim($line['receipt_group'] ?? '');
            if ($group !== '') {
                $receiptGroups[$group] = ($receiptGroups[$group] ?? 0) + $amount;
            } else {
                $unmappedSubtotal += $amount;
                $unmappedCount++;
            }
        }

        if ($subtotal < 0) {
            $issues[] = 'The known charges and adjustments produce a negative subtotal.';
            $invalid = true;
        }

        $status = match (true) {
            $invalid => 'rule_gap',
            $missing => 'missing_input',
            $tasks !== [] => 'review_required',
            default => 'complete',
        };

        return [
            'sku' => $sku, 'status' => $status, 'lines' => $lines, 'tasks' => $tasks, 'issues' => $issues,
            'authority' => $authority,
            'receipt_groups' => $receiptGroups, 'unmapped_subtotal_minor' => $unmappedSubtotal, 'unmapped_count' => $unmappedCount,
            'known_subtotal_minor' => $subtotal, 'total_minor' => $status === 'complete' ? $subtotal : null,
        ];
    }

    private function price(array $fee, ?int $employees, ?string $area): array
    {
        $type = $fee['charge_type'] ?? 'fee';
        if (! in_array($type, self::CHARGE_TYPES, true)) {
            return $this->unresolved('rule_gap', 'Choose a supported charge type.');
        }
        $min = $type === 'adjustment' ? -999_999_999_999 : 1;

        return match ($fee['outcome'] ?? null) {
            'fixed' => $this->validMinor($fee['minor'] ?? null, $min)
                ? $this->priced($fee['minor']) : $this->unresolved('rule_gap', 'Enter a valid fixed fee.'),
            'no_charge' => $this->priced(0),
            'manual' => $this->unresolved('review_required', 'An officer must determine this fee.'),
            'per_employee' => $this->employeeFee($fee['unit_minor'] ?? null, $employees),
            'area_band' => $this->areaFee($fee['bands'] ?? [], $area),
            default => $this->unresolved('rule_gap', 'Unsupported fee calculation.'),
        };
    }

    private function employeeFee(mixed $rate, ?int $employees): array
    {
        if (! $this->validMinor($rate, 1)) {
            return $this->unresolved('rule_gap', 'Enter a positive fee per employee.');
        }
        if ($employees === null || $employees < 0) {
            return $this->unresolved('missing_input', 'Enter a non-negative employee count.');
        }
        if ($employees > intdiv(999_999_999_999, $rate)) {
            return $this->unresolved('missing_input', 'The employee fee exceeds the supported amount.');
        }

        return $this->priced($employees * $rate) + ['input' => $employees.($employees === 1 ? ' employee' : ' employees'), 'unit_minor' => $rate];
    }

    private function areaFee(array $bands, ?string $area): array
    {
        $ranges = [];
        foreach ($bands as $band) {
            $min = $this->areaUnits($band['min'] ?? null);
            $max = ($band['max'] ?? null) === null ? PHP_INT_MAX : $this->areaUnits($band['max']);
            if ($min === null || $max === null || $max < $min || ! $this->validMinor($band['minor'] ?? null, 0)) {
                return $this->unresolved('rule_gap', 'An area band has invalid bounds or a fee.');
            }
            $ranges[] = ['min' => $min, 'max' => $max, 'band' => $band];
        }
        if ($ranges === []) {
            return $this->unresolved('rule_gap', 'Add at least one floor-area band.');
        }
        usort($ranges, fn ($left, $right) => $left['min'] <=> $right['min']);
        $last = -1;
        foreach ($ranges as $range) {
            if ($range['min'] <= $last) {
                return $this->unresolved('rule_gap', 'Floor-area bands overlap.');
            }
            $last = $range['max'];
        }

        $units = $this->areaUnits($area);
        if ($units === null || $units === 0) {
            return $this->unresolved('missing_input', 'Enter a positive floor area with up to two decimal places.');
        }
        foreach ($ranges as $range) {
            if ($range['min'] <= $units && $units <= $range['max']) {
                return $this->priced($range['band']['minor']) + ['input' => $area.' m²', 'band' => $range['band']];
            }
        }

        return $this->unresolved('rule_gap', 'No fee band covers this floor area.') + ['input' => $area.' m²'];
    }

    public function areaUnits(mixed $area): ?int
    {
        if (! is_string($area) || ! preg_match('/\A([0-9]{1,9})(?:\.([0-9]{1,2}))?\z/', $area, $parts)) {
            return null;
        }

        return (int) $parts[1] * 100 + (int) str_pad($parts[2] ?? '', 2, '0');
    }

    private function validMinor(mixed $value, int $min): bool
    {
        return is_int($value) && $value >= $min && $value <= 999_999_999_999;
    }

    private function priced(int $minor): array
    {
        return ['status' => 'priced', 'amount_minor' => $minor];
    }

    private function unresolved(string $status, string $message): array
    {
        return ['status' => $status, 'amount_minor' => null, 'message' => $message];
    }

    private function gap(string $sku, string $message): array
    {
        return [
            'sku' => $sku, 'status' => 'rule_gap', 'lines' => [], 'tasks' => [], 'issues' => [$message],
            'authority' => null, 'receipt_groups' => [], 'unmapped_subtotal_minor' => 0, 'unmapped_count' => 0,
            'known_subtotal_minor' => 0, 'total_minor' => null,
        ];
    }
}
