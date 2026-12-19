<?php

namespace App\Domain\BusinessPermits;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Webkul\Product\Models\Product;

final class FixedBusinessFees
{
    public function __construct(private PermitPricingCalculator $calculator) {}

    public function review(array $draft): array
    {
        $rules = [
            'rules' => 'required|array:default,categories,skus',
            'rules.default' => 'required|array:authority,components',
            'rules.default.authority' => 'required|string|max:120',
            'rules.categories' => 'required|array|max:20',
            'rules.categories.*' => 'array:components',
            'rules.skus' => 'required|array|max:2',
            'rules.skus.*' => 'required|array:category,components',
            'rules.skus.*.category' => 'required|string|max:64',
        ];
        foreach (['rules.default', 'rules.categories.*', 'rules.skus.*'] as $layer) {
            $rules += [
                "$layer.components" => 'sometimes|array|max:20',
                "$layer.components.*" => 'required|array:label,office,outcome,minor,scope,product_sku,unit_minor,bands',
                "$layer.components.*.label" => 'required|string|max:120',
                "$layer.components.*.office" => 'required|string|max:64',
                "$layer.components.*.outcome" => 'required|in:fixed,no_charge,per_employee,area_band',
                "$layer.components.*.minor" => 'required_if:'.$layer.'.components.*.outcome,fixed|integer|min:1|max:999999999999',
                "$layer.components.*.scope" => 'required|in:per_lob,per_premises,per_application',
                "$layer.components.*.product_sku" => 'sometimes|required|string|max:80',
                "$layer.components.*.unit_minor" => "required_if:$layer.components.*.outcome,per_employee|integer|min:1|max:999999999999",
                "$layer.components.*.bands" => "required_if:$layer.components.*.outcome,area_band|array|min:1|max:20",
                "$layer.components.*.bands.*" => 'required|array:min,max,minor',
                "$layer.components.*.bands.*.min" => ['required', 'string', 'regex:/\A[0-9]{1,9}(?:\.[0-9]{1,2})?\z/'],
                "$layer.components.*.bands.*.max" => ['present', 'nullable', 'string', 'regex:/\A[0-9]{1,9}(?:\.[0-9]{1,2})?\z/'],
                "$layer.components.*.bands.*.minor" => 'required|integer|min:0|max:999999999999',
            ];
        }
        Validator::make(['rules' => $draft], $rules)->validate();
        $skus = array_keys($draft['skus']);
        $this->require(array_diff($skus, app(PermitCommissioning::class)->skus()) === [], 'Choose available permit classifications.');
        $measured = $this->measuredRules($draft, $skus);
        $revision = $measured ? app(PermitQuestionRevisions::class)->selected() : null;
        $questions = $revision ? app(PermitQuestionRevisions::class)->read($revision) : [];
        $samples = [];
        foreach ($skus as $sku) {
            $rules = $measured[$sku] ?? [];
            $input = $this->reviewInputs($sku, $rules, $questions[$sku]['questions'] ?? []);
            foreach ($input['areas'] as $area) {
                $samples[] = $this->reviewScenario($draft, [$sku], $input['employees'], $area, $rules ? $revision : null);
            }
        }
        if (count($skus) > 1) {
            $combined = $this->reviewInputs(implode(' + ', $skus), array_merge(...array_values($measured ?: [[]])),
                app(PermitClassifications::class)->questions($questions, array_fill_keys($skus, '')));
            foreach ($combined['areas'] as $area) {
                $samples[] = $this->reviewScenario($draft, $skus, $combined['employees'], $area, $revision);
            }
        }

        return $samples;
    }

    private function reviewScenario(array $draft, array $skus, ?int $employees, ?string $area, ?object $revision): array
    {
        $result = $this->calculator->calculateForBusinesses($draft, $skus, $employees, $area);
        $this->lines($result, errorField: 'fixed_fees');

        return ['businesses' => $skus, 'estimate' => $result] + ($revision ? [
            'sample_inputs' => ['employee_count' => $employees, 'floor_area_m2' => $area],
            'question_revision_id' => (int) $revision->id,
        ] : []);
    }

    private function reviewInputs(string $label, array $rules, array $questions): array
    {
        $keys = $this->measurementKeys($rules);
        $employees = null;
        $areas = [null];
        if (in_array('employee_count', $keys, true)) {
            $question = $questions['employee_count'] ?? [];
            $minimum = (int) ($question['minimum'] ?? 0);
            $maximum = (int) ($question['maximum'] ?? 999_999_999);
            $this->require(($question['required'] ?? false) && ($question['type'] ?? null) === 'integer'
                && ($question['scope'] ?? null) === 'application'
                && $minimum >= 0 && $maximum >= $minimum && $maximum <= 999_999_999,
                "{$label}: Select a published question revision with a required non-negative employee count.", 'fixed_fees');
            $employees = max($minimum, min(1, $maximum));
        }
        if (in_array('floor_area_m2', $keys, true)) {
            $question = $questions['floor_area_m2'] ?? [];
            $minimum = $this->calculator->areaUnits($question['minimum'] ?? null);
            $maximum = $this->calculator->areaUnits($question['maximum'] ?? '999999999.99');
            $this->require(($question['required'] ?? false) && ($question['type'] ?? null) === 'decimal'
                && ($question['scope'] ?? null) === 'application' && ($question['units'] ?? null) === 'm²'
                && (int) ($question['precision'] ?? 0) === 2 && $minimum > 0 && $maximum >= $minimum,
                "{$label}: Select a published question revision with a required positive floor area in m² and two decimal places.", 'fixed_fees');
            $points = [$minimum];
            foreach ($rules as $rule) {
                if ($rule['outcome'] !== 'area_band') {
                    continue;
                }
                foreach ($rule['bands'] as $band) {
                    $start = $this->calculator->areaUnits($band['min']);
                    $end = $this->calculator->areaUnits($band['max']);
                    // A band start or the first value after a band ends can change coverage.
                    foreach ([$start, $end === null ? null : $end + 1] as $point) {
                        if ($point !== null && $point >= $minimum && $point <= $maximum) {
                            $points[] = $point;
                        }
                    }
                }
            }
            sort($points, SORT_NUMERIC);
            $areas = array_map(fn (int $point) => sprintf('%d.%02d', intdiv($point, 100), $point % 100), array_values(array_unique($points)));
        }

        return compact('employees', 'areas');
    }

    public function publish(string $municipality, array $draft, int $actor, ?int $reviewedQuestions = null): int
    {
        return DB::transaction(function () use ($municipality, $draft, $actor, $reviewedQuestions) {
            if ($reviewedQuestions !== null) {
                DB::table('permit_commissioning_settings')->where('id', 1)->lockForUpdate()->first();
            }
            $scenarios = $this->review($draft);
            $this->require($reviewedQuestions === null || in_array($reviewedQuestions, array_column($scenarios, 'question_revision_id'), true),
                'The selected question revision changed. Review the fee draft again.', 'fixed_fees');
            $json = json_encode($draft + ['kind' => 'fixed_business_fees'], JSON_THROW_ON_ERROR);
            $hash = hash('sha256', $json);
            DB::table('permit_rule_revisions')->insertOrIgnore([
                'municipality_key' => $municipality, 'rules' => $json, 'fingerprint' => $hash,
                'published_at' => now(), 'published_by' => $actor,
            ]);

            return (int) DB::table('permit_rule_revisions')->where('municipality_key', $municipality)->where('fingerprint', $hash)->value('id');
        });
    }

    public function options(string $sku): array
    {
        $revision = $this->revision();

        return $this->optionsFor($sku, $revision ? $this->document($revision) : []);
    }

    public function eligibleClassifications(): array
    {
        $revision = $this->revision();

        return $revision ? array_keys($this->document($revision)['skus']) : [];
    }

    public function pin(BusinessPermitApplication $application, ?string $second, ?array $declaration = null): void
    {
        if ($application->status !== ApplicationStatus::Draft && $second === null) {
            return;
        }
        $revision = $this->revision();
        $draft = $revision ? $this->document($revision) : [];
        $options = $this->optionsFor($application->fee_sku, $draft);
        if ($options === [] && $second === null) {
            return;
        }

        if ($second !== null && ! $application->classification_selection) {
            $this->require(! app(PermitClassifications::class)->retired($second), 'Choose an available second line of business.');
        }
        $this->require(isset($options[$application->fee_sku])
            && ($second === null || ($second !== $application->fee_sku && isset($options[$second]))), 'Choose a different eligible line of business.');
        $this->require($application->status === ApplicationStatus::Draft, 'The submitted lines of business are frozen.');
        $skus = array_values(array_filter([$application->fee_sku, $second]));
        $labels = ($application->classification_selection ?? []) + $options;
        $pricing = [];
        $employees = $area = null;
        $keys = $this->measurementKeys(array_merge(...array_values($this->measuredRules($draft, $skus))));
        if ($keys) {
            $rules = [
                'employee_count' => ['required', 'string', 'regex:/\A[0-9]{1,9}\z/'],
                'floor_area_m2' => ['required', 'string', 'numeric', 'gt:0', 'regex:/\A[0-9]{1,9}(?:\.[0-9]{1,2})?\z/'],
            ];
            $facts = Validator::make($declaration['answers'] ?? [], array_intersect_key($rules, array_flip($keys)), [
                'employee_count.required' => 'Sign an application with an employee count before submitting.',
                'floor_area_m2.required' => 'Sign an application with its floor area before submitting.',
            ])->validate();
            $employees = isset($facts['employee_count']) ? (int) $facts['employee_count'] : null;
            $area = $facts['floor_area_m2'] ?? null;
            $pricing = [
                'inputs' => $facts,
                'question_revision_id' => $declaration['question_revision_id'],
                'question_fingerprint' => $declaration['question_fingerprint'],
                'rule_fingerprint' => $revision->fingerprint,
            ];
        }
        $result = $this->calculator->calculateForBusinesses($draft, $skus, $employees, $area);
        $lines = $this->lines($result, $labels);
        $snapshot = [
            'sku' => $application->fee_sku, 'tasks' => [], 'businesses' => $skus,
            'business_labels' => array_map(fn ($sku) => $labels[$sku], $skus),
            'fixed_business_lines' => $lines,
        ];
        if ($pricing) {
            $snapshot['measured_fee_evidence'] = $pricing + ['calculations' => $result['lines']];
        }
        $snapshot = json_encode($snapshot, JSON_THROW_ON_ERROR);
        DB::table('permit_application_rule_pins')->insert([
            'application_id' => $application->id, 'revision_id' => $revision->id, 'fingerprint' => $revision->fingerprint,
            'effective_rules' => $snapshot, 'effective_hash' => hash('sha256', $snapshot), 'created_at' => now(),
        ]);
    }

    private function measuredRules(array $draft, array $skus): array
    {
        $measured = [];
        foreach ($skus as $sku) {
            $lines = $this->calculator->calculate($draft, $sku)['lines'];
            $rules = array_filter(array_column($lines, 'rule'), fn ($rule) => in_array($rule['outcome'], ['per_employee', 'area_band'], true));
            if ($rules) {
                $measured[$sku] = array_values($rules);
            }
        }

        return $measured;
    }

    private function measurementKeys(array $rules): array
    {
        return array_values(array_intersect_key(
            ['per_employee' => 'employee_count', 'area_band' => 'floor_area_m2'],
            array_flip(array_column($rules, 'outcome')),
        ));
    }

    public function published(): Builder
    {
        return DB::table('permit_rule_revisions')->whereRaw(db_grammar()->jsonExtractText('rules', '$.kind').' = ?', ['fixed_business_fees']);
    }

    public function selectedId(): ?int
    {
        $id = DB::table('permit_commissioning_settings')->where('id', 1)->value('fixed_business_revision_id')
            ?? config('permit-workflow.fixed_business_revision_id');

        return $id ? (int) $id : null;
    }

    public function selectRevision(int $id): void
    {
        DB::transaction(function () use ($id) {
            $record = $this->published()->find($id);
            $this->review(array_diff_key($this->document($record), ['kind' => true]));
            DB::table('permit_commissioning_settings')->insertOrIgnore(['id' => 1]);
            DB::table('permit_commissioning_settings')->where('id', 1)->update(['fixed_business_revision_id' => $id]);
        });
    }

    private function optionsFor(string $sku, array $draft): array
    {
        if (! isset($draft['skus'][$sku])) {
            return [];
        }

        return array_intersect_key(app(PermitCommissioning::class)->classificationNames(), $draft['skus']);
    }

    private function revision(): ?object
    {
        $id = $this->selectedId();
        if ($id === null) {
            return null;
        }
        $revision = $this->published()->find($id);
        $this->document($revision);

        return $revision;
    }

    private function document(?object $revision): array
    {
        $this->require($revision && hash_equals($revision->fingerprint, hash('sha256', $revision->rules)), 'The fixed-fee revision is unavailable.');

        return json_decode($revision->rules, true, flags: JSON_THROW_ON_ERROR);
    }

    private function lines(array $result, array $labels = [], string $errorField = 'second_business'): array
    {
        $messages = array_values(array_filter(array_column($result['lines'], 'message')));
        $this->require($result['status'] === 'complete' && $result['total_minor'] > 0,
            $messages[0] ?? $result['issues'][0] ?? 'The selected businesses need a complete positive assessment.', $errorField);
        $lines = [];
        $names = $labels + app(PermitCommissioning::class)->classificationNames();
        foreach ($result['lines'] as $id => $line) {
            $this->require(strlen($id) <= 160, 'Use a shorter fee component identity.', $errorField);
            if ($line['amount_minor'] === 0) {
                continue;
            }
            $sku = $line['rule']['product_sku'] ?? $line['business_sku'] ?? null;
            $this->require($sku && Product::where('sku', $sku)->where('type', 'virtual')->exists(), 'Every payable charge needs a virtual Bagisto product.', $errorField);
            $minor = $line['amount_minor'];
            $lines['Fixed business fee / '.$id] = [
                'product_sku' => $sku,
                'description' => $line['label'].(isset($line['business_sku']) ? ' · '.($names[$line['business_sku']] ?? $line['business_sku']) : ''),
                'amount' => sprintf('%d.%02d', intdiv($minor, 100), $minor % 100),
            ];
        }

        return $lines;
    }

    private function require(bool $valid, string $message, string $field = 'second_business'): void
    {
        if (! $valid) {
            throw ValidationException::withMessages([$field => $message]);
        }
    }
}
