<?php

namespace App\Domain\BusinessPermits;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class PermitQuestionPreview
{
    private const KEY = 'regex:/\A[a-z][a-z0-9_-]{0,63}\z/';

    public function resolve(array $questions, array $assignments): array
    {
        $definitions = [];
        foreach ($questions as $number => $question) {
            $this->validateRow($question, [
                'key' => ['required', self::KEY], 'label' => 'required|string|max:120',
                'help' => 'nullable|string|max:255', 'type' => 'required|in:integer,decimal,boolean,choice',
                'units' => 'nullable|string|max:30', 'minimum' => 'nullable|decimal:0,2|between:0,999999999',
                'maximum' => 'nullable|decimal:0,2|between:0,999999999',
                'precision' => 'nullable|integer|min:0|max:2', 'choices' => 'nullable|string|max:250',
            ], 'Questions', $number);
            $key = $question['key'];
            if (isset($definitions[$key])) {
                $this->error('Questions', $number, 'The question key is repeated.');
            }
            $numberInput = in_array($question['type'], ['integer', 'decimal'], true);
            if ((! $numberInput && ($question['minimum'] !== null || $question['maximum'] !== null || $question['precision'] !== null))
                || ($question['minimum'] !== null && $question['maximum'] !== null && $question['minimum'] > $question['maximum'])
                || ($question['type'] === 'decimal' && $question['precision'] === null)) {
                $this->error('Questions', $number, 'Check numeric bounds and precision for this question type.');
            }
            $precision = (int) ($question['precision'] ?? 0);
            foreach (['minimum', 'maximum'] as $bound) {
                $value = $question[$bound];
                if ($value !== null && str_contains($value, '.') && strlen(explode('.', $value)[1]) > $precision) {
                    $this->error('Questions', $number, 'The bounds exceed the allowed precision.');
                }
            }
            if ($question['type'] === 'integer' && $precision !== 0) {
                $this->error('Questions', $number, 'Use zero precision for whole numbers.');
            }
            $choices = $question['choices'] === null ? [] : array_map('trim', explode('|', $question['choices']));
            if (($question['type'] === 'choice' && (count($choices) < 2 || in_array('', $choices, true) || $choices !== array_values(array_unique($choices))))
                || ($question['type'] !== 'choice' && $choices !== [])) {
                $this->error('Questions', $number, 'Use distinct, nonempty choices separated by a vertical bar for choice questions.');
            }
            $definitions[$key] = array_replace($question, ['choices' => $choices, 'precision' => $numberInput ? $precision : null]);
        }

        $layers = [];
        $categoryBySku = [];
        $scopeByQuestion = [];
        foreach ($assignments as $number => $row) {
            $this->validateRow($row, [
                'question' => 'required|string', 'target' => 'required|in:lgu,category,sku',
                'target_key' => 'nullable|string|max:100', 'scope' => 'required|in:application,lob',
                'required' => 'required|in:yes,no', 'commissioning_category' => ['nullable', self::KEY],
            ], 'Question assignments', $number);
            [$question, $target, $key, $category] = [$row['question'], $row['target'], $row['target_key'], $row['commissioning_category']];
            if (! isset($definitions[$question]) || ($target === 'lgu') !== ($key === null) || ($target === 'sku') !== ($category !== null)) {
                $this->error('Question assignments', $number, 'Check the question key, target and commissioning category.');
            }
            if ($target === 'category' && preg_match('/\A[a-z][a-z0-9_-]{0,63}\z/', $key) !== 1) {
                $this->error('Question assignments', $number, 'Enter a valid commissioning category key.');
            }
            if (isset($scopeByQuestion[$question]) && $scopeByQuestion[$question] !== $row['scope']) {
                $this->error('Question assignments', $number, "Keep the scope of {$question} consistent across assignments.");
            }
            $scopeByQuestion[$question] = $row['scope'];
            if (isset($layers[$target][$key][$question]) || ($target === 'sku' && isset($categoryBySku[$key]) && $categoryBySku[$key] !== $category)) {
                $this->error('Question assignments', $number, 'Resolve the duplicate question or conflicting category for this SKU.');
            }
            if ($target === 'sku') {
                $categoryBySku[$key] = $category;
            }
            $layers[$target][$key][$question] = ['scope' => $row['scope'], 'required' => $row['required'] === 'yes', 'source' => $target];
        }

        if ($categoryBySku === [] || array_diff(array_keys($layers['category'] ?? []), $categoryBySku)) {
            $this->error('Question assignments', 0, 'Map at least one permit SKU to each listed commissioning category.');
        }
        $products = DB::table('product_flat')->where('channel', core()->getCurrentChannel()->code)
            ->where('locale', app()->getLocale())->where('status', 1)->where('visible_individually', 1)
            ->where('sku', 'like', 'MAYOR-%')->whereIn('sku', array_keys($categoryBySku))->pluck('name', 'sku');
        $names = app(PermitClassifications::class)->names() + $products->all();

        $results = [];
        foreach ($categoryBySku as $sku => $category) {
            if (! isset($names[$sku])) {
                $this->error('Question assignments', 0, "Register the classification or enable the legacy permit SKU {$sku} first.");
            }
            $layersForSku = [$layers['lgu'][''] ?? [], $layers['category'][$category] ?? [], $layers['sku'][$sku]];
            $effective = [];
            foreach ($layersForSku as $layer) {
                foreach ($layer as $key => $assignment) {
                    $effective[$key] = $definitions[$key] + $assignment;
                }
            }
            $results[$sku] = ['name' => $names[$sku], 'category' => $category, 'questions' => $effective];
        }

        return $results;
    }

    private function validateRow(array $row, array $rules, string $sheet, int $number): void
    {
        $validator = Validator::make($row, $rules);
        if ($validator->fails()) {
            $this->error($sheet, $number, $validator->errors()->first());
        }
    }

    private function error(string $sheet, int $number, string $message): never
    {
        $location = $number ? "{$sheet} row {$number}" : $sheet;
        throw ValidationException::withMessages(['workbook' => "{$location}. {$message}"]);
    }
}
