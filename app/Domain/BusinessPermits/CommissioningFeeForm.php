<?php

namespace App\Domain\BusinessPermits;

use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class CommissioningFeeForm
{
    public function rules(array $input): array
    {
        $money = ['nullable', 'regex:/\A(?:0|[1-9][0-9]{0,9})(?:\.[0-9]{1,2})?\z/'];
        $data = Validator::make($input, [
            'municipality' => ['required', 'regex:/\A[a-z][a-z0-9_-]{0,63}\z/'],
            'authority' => 'required|string|max:120',
            'category' => 'required|string|max:64',
            'treasury_outcome' => 'required|in:fixed,no_charge',
            'treasury_fee' => ['required_if:treasury_outcome,fixed', ...$money],
            'engineering_outcome' => 'required|in:inherit,fixed,no_charge',
            'engineering_fee' => ['required_if:engineering_outcome,fixed', ...$money],
            'classifications' => 'required|array:0,1|required_array_keys:0,1',
            'classifications.*' => 'required|array:sku,outcome,fee,site_visit',
            'classifications.0.sku' => 'required|string',
            'classifications.*.sku' => ['nullable', 'distinct', Rule::in(app(PermitCommissioning::class)->skus())],
            'classifications.*.outcome' => 'required|in:inherit,fixed,no_charge',
            'classifications.*.fee' => ['required_if:classifications.*.outcome,fixed', ...$money],
            'classifications.*.site_visit' => 'sometimes|boolean',
        ])->validate();

        $name = $data['category'];
        $category = preg_match('/\A[a-z][a-z0-9_-]{0,63}\z/', $name) ? $name : Str::slug($name);
        if (! preg_match('/\A[a-z][a-z0-9_-]{0,63}\z/', $category)) {
            throw ValidationException::withMessages(['category' => 'Enter a fee group name that begins with a letter.']);
        }

        $rules = [
            'default' => ['authority' => $data['authority'], 'fees' => [
                'treasury' => $this->fee($data['treasury_outcome'], $data['treasury_fee'] ?? null, 'treasury_fee'),
            ]],
            'categories' => [$category => []],
            'skus' => [],
        ];
        if ($data['engineering_outcome'] !== 'inherit') {
            $rules['categories'][$category]['fees']['engineering'] = $this->fee(
                $data['engineering_outcome'], $data['engineering_fee'] ?? null, 'engineering_fee'
            );
        }
        foreach ($data['classifications'] as $index => $row) {
            $sku = $row['sku'] ?? null;
            if (! $sku) {
                if ($row['outcome'] !== 'inherit' || ! empty($row['site_visit'])) {
                    throw ValidationException::withMessages(["classifications.{$index}.sku" => 'Choose the classification these overrides apply to.']);
                }

                continue;
            }

            $selection = ['category' => $category];
            if ($row['outcome'] !== 'inherit') {
                $selection['fees']['treasury'] = $this->fee($row['outcome'], $row['fee'] ?? null, "classifications.{$index}.fee");
            }
            if (! empty($row['site_visit'])) {
                $selection['exceptions']['altered-premises'] = ['when' => 'premises_altered', 'office' => 'engineering', 'action' => 'Site visit'];
            }
            $rules['skus'][$sku] = $selection;
        }

        return ['municipality' => $data['municipality'], 'rules' => json_encode($rules, JSON_THROW_ON_ERROR)];
    }

    private function fee(string $outcome, ?string $amount, string $field): array
    {
        if ($outcome === 'no_charge') {
            return ['outcome' => 'no_charge'];
        }
        [$pesos, $cents] = array_pad(explode('.', $amount ?? '', 2), 2, '');
        $minor = (int) $pesos * 100 + (int) str_pad($cents, 2, '0');
        if ($minor === 0) {
            throw ValidationException::withMessages([$field => 'Enter an amount greater than zero, or choose No charge.']);
        }

        return ['outcome' => 'fixed', 'minor' => $minor];
    }
}
