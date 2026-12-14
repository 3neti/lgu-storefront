<?php

namespace App\Domain\BusinessPermits;

use Illuminate\Validation\ValidationException;

class CommissioningRulePreview
{
    public function resolve(array $draft, string $sku, ?bool $altered, bool $allowEmptyFees = false): array
    {
        if (! isset($draft['skus'][$sku])) {
            throw ValidationException::withMessages(['sku' => 'Choose a SKU in the commissioning draft.']);
        }

        $override = $draft['skus'][$sku];
        $category = $override['category'];
        if (! isset($draft['categories'][$category])) {
            throw ValidationException::withMessages(['sku' => 'Assign an explicit commissioning category to this SKU.']);
        }

        $layers = [
            'Municipality' => $draft['default'],
            'Category: '.$category => $draft['categories'][$category],
            'SKU: '.$sku => $override,
        ];
        $fees = [];
        $exceptions = [];
        $authority = null;
        foreach ($layers as $source => $layer) {
            $authority = $layer['authority'] ?? $authority;
            foreach ($layer['fees'] ?? [] as $office => $fee) {
                $fees[$office] = [...$fee, 'source' => $source];
            }
            foreach ($layer['exceptions'] ?? [] as $code => $exception) {
                $exceptions[$code] = [...$exception, 'source' => $source];
            }
        }

        $errors = [];
        $tasks = [];
        $total = 0;
        if (blank($authority)) {
            $errors[] = 'Provide a municipal authority reference.';
        }
        if ($fees === [] && ! $allowEmptyFees) {
            $errors[] = 'Set at least one explicit fee outcome.';
        }
        foreach ($fees as $office => $fee) {
            if (($fee['outcome'] ?? null) === 'manual') {
                $tasks[] = ['office' => $office, 'action' => 'Determine fee', 'source' => $fee['source']];
                $total = null;
            } elseif (($fee['outcome'] ?? null) === 'fixed' && is_int($fee['minor'] ?? null) && $fee['minor'] > 0) {
                if ($total !== null) {
                    $total += $fee['minor'];
                }
            } elseif (($fee['outcome'] ?? null) !== 'no_charge') {
                $errors[] = 'Invalid fee outcome for '.$office.'.';
            }
        }
        foreach ($exceptions as $exception) {
            if (($exception['when'] ?? null) !== 'premises_altered' || ! in_array($exception['action'] ?? null, ['Request documents', 'Site visit', 'Manual determination'], true)
                || blank($exception['office'] ?? null)) {
                $errors[] = 'An exception has an unsupported condition, action, or missing office.';
            } elseif ($altered === true) {
                $tasks[] = ['office' => $exception['office'], 'action' => $exception['action'], 'source' => $exception['source']];
            }
        }
        if ($exceptions && $altered === null) {
            $errors[] = 'Answer whether the premises have been altered.';
        }

        return compact('sku', 'category', 'authority', 'fees', 'tasks', 'errors') + [
            'question_required' => $exceptions !== [],
            'total_minor' => $errors || $tasks ? null : $total,
        ];
    }
}
