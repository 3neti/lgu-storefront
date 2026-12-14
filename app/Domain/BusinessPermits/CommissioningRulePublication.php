<?php

namespace App\Domain\BusinessPermits;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use JsonException;

class CommissioningRulePublication
{
    public function __construct(private CommissioningRulePreview $preview) {}

    public function review(string $municipality, string $json): array
    {
        try {
            $rules = json_decode($json, true, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw ValidationException::withMessages(['rules' => 'Enter a valid JSON rule document.']);
        }

        // The production assessment still consumes the legacy office-keyed fee shape.
        if (is_array($rules)) {
            foreach ([$rules['default'] ?? null, ...(array) ($rules['categories'] ?? []), ...(array) ($rules['skus'] ?? [])] as $entry) {
                if (is_array($entry) && array_key_exists('components', $entry)) {
                    throw ValidationException::withMessages(['rules' => 'Calculator fee components are available for preview only.']);
                }
            }
        }

        $layer = 'array:authority,fees,exceptions';
        $constraints = [
            'document' => 'required|array:default,categories,skus',
            'document.default' => ['present', $layer],
            'document.categories' => 'required|array|max:50',
            'document.categories.*' => [$layer],
            'document.skus' => 'required|array|max:100',
            'document.skus.*' => 'required|array:category,authority,fees,exceptions',
            'document.skus.*.category' => 'required|string|max:64',
        ];
        foreach (['document.default', 'document.categories.*', 'document.skus.*'] as $prefix) {
            $constraints += [
                "{$prefix}.authority" => 'sometimes|required|string|max:120',
                "{$prefix}.fees" => 'sometimes|array|max:25',
                "{$prefix}.fees.*" => 'required|array:outcome,minor',
                "{$prefix}.fees.*.outcome" => ['required', Rule::in(['fixed', 'no_charge', 'manual'])],
                "{$prefix}.fees.*.minor" => 'sometimes|integer|min:1|max:999999999999',
                "{$prefix}.exceptions" => 'sometimes|array|max:25',
                "{$prefix}.exceptions.*" => 'required|array:when,office,action',
                "{$prefix}.exceptions.*.when" => 'required|in:premises_altered',
                "{$prefix}.exceptions.*.office" => 'required|string|max:64',
                "{$prefix}.exceptions.*.action" => ['required', Rule::in(['Request documents', 'Site visit', 'Manual determination'])],
            ];
        }
        Validator::make(['document' => $rules], $constraints)->validate();
        $skus = app(PermitCommissioning::class)->skus();
        $offices = DB::table('permit_offices')->where('municipality_key', $municipality)->where('active', true)->pluck('code')->all();
        $results = [];
        foreach ($rules['skus'] as $sku => $selection) {
            if (! in_array($sku, $skus, true)) {
                throw ValidationException::withMessages(['rules' => "SKU {$sku} is not an active permit classification."]);
            }
            foreach ([false, true] as $altered) {
                $result = $this->preview->resolve($rules, $sku, $altered);
                $requiredOffices = array_unique([...array_keys($result['fees']), ...array_column($result['tasks'], 'office')]);
                if ($result['errors'] || array_diff($requiredOffices, $offices)) {
                    throw ValidationException::withMessages(['rules' => [
                        ...$result['errors'],
                        ...array_map(fn ($office) => "Office {$office} must be active for {$municipality}.", array_diff($requiredOffices, $offices)),
                    ]]);
                }
                $results[$sku][$altered ? 'altered' : 'unchanged'] = $result;
            }
        }

        return $results;
    }

    public function publish(string $municipality, string $json, int $actor): int
    {
        return DB::transaction(function () use ($municipality, $json, $actor) {
            $this->review($municipality, $json);
            $fingerprint = hash('sha256', $json);
            DB::table('permit_rule_revisions')->insertOrIgnore([
                'municipality_key' => $municipality, 'fingerprint' => $fingerprint, 'rules' => $json,
                'published_by' => $actor, 'published_at' => now(),
            ]);

            return (int) DB::table('permit_rule_revisions')->where('municipality_key', $municipality)
                ->where('fingerprint', $fingerprint)->value('id');
        });
    }
}
