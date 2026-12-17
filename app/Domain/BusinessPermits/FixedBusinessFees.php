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
        $measured = $this->measuredComponents($draft);
        if ($measured) {
            $this->authorizeMeasuredFees($skus);
            $areas = ['0.01'];
            foreach ($measured as $component) {
                foreach ($component['bands'] ?? [] as $band) {
                    if ((float) $band['min'] > 0) {
                        $areas[] = $band['min'];
                    }
                }
            }

            return array_map(function (string $area) use ($draft, $skus) {
                $result = $this->calculator->calculateForBusinesses($draft, $skus, 1, $area);
                $this->lines($result);

                return ['businesses' => $skus, 'estimate' => $result, 'sample_area' => $area];
            }, array_values(array_unique($areas)));
        }
        $scenarios = array_map(fn ($sku) => [$sku], $skus);
        if (count($skus) > 1) {
            $scenarios[] = $skus;
        }

        return array_map(function (array $selection) use ($draft) {
            $result = $this->calculator->calculateForBusinesses($draft, $selection);
            $this->lines($result);

            return ['businesses' => $selection, 'estimate' => $result];
        }, $scenarios);
    }

    public function publish(string $municipality, array $draft, int $actor): int
    {
        $this->review($draft);

        return DB::transaction(function () use ($municipality, $draft, $actor) {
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
        if ($this->measuredComponents($draft)) {
            $this->authorizeMeasuredFees($skus);
            $facts = Validator::make($declaration['answers'] ?? [], [
                'employee_count' => ['required', 'regex:/\A[0-9]{1,9}\z/'],
                'floor_area_m2' => ['required', 'string', 'numeric', 'gt:0', 'regex:/\A[0-9]{1,9}(?:\.[0-9]{1,2})?\z/'],
            ], [
                'employee_count.required' => 'Sign an application with an employee count before submitting.',
                'floor_area_m2.required' => 'Sign an application with its floor area before submitting.',
            ])->validate();
            $employees = (int) $facts['employee_count'];
            $area = $facts['floor_area_m2'];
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

    private function measuredComponents(array $draft): array
    {
        $measured = [];
        foreach ([$draft['default'], ...array_values($draft['categories']), ...array_values($draft['skus'])] as $layer) {
            foreach ($layer['components'] ?? [] as $component) {
                if (in_array($component['outcome'], ['per_employee', 'area_band'], true)) {
                    $measured[] = $component;
                }
            }
        }

        return $measured;
    }

    private function authorizeMeasuredFees(array $skus): void
    {
        $sku = config('permit-workflow.development_measured_fee_sku');
        $this->require(app()->environment('local', 'testing') && is_string($sku) && $sku !== '' && $skus === [$sku],
            'Only fixed and explicit no-charge rules are supported outside the configured development SKU.');
    }

    public function published(): Builder
    {
        return DB::table('permit_rule_revisions')->where('rules->kind', 'fixed_business_fees');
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

    private function lines(array $result, array $labels = []): array
    {
        $this->require($result['status'] === 'complete' && $result['total_minor'] > 0, 'The selected businesses need a complete positive fixed-fee assessment.');
        $lines = [];
        $names = $labels + app(PermitCommissioning::class)->classificationNames();
        foreach ($result['lines'] as $id => $line) {
            $this->require(strlen($id) <= 160, 'Use a shorter fee component identity.');
            if ($line['amount_minor'] === 0) {
                continue;
            }
            $sku = $line['rule']['product_sku'] ?? $line['business_sku'] ?? null;
            $this->require($sku && Product::where('sku', $sku)->where('type', 'virtual')->exists(), 'Every payable charge needs a virtual Bagisto product.');
            $minor = $line['amount_minor'];
            $lines['Fixed business fee / '.$id] = [
                'product_sku' => $sku,
                'description' => $line['label'].(isset($line['business_sku']) ? ' · '.($names[$line['business_sku']] ?? $line['business_sku']) : ''),
                'amount' => sprintf('%d.%02d', intdiv($minor, 100), $minor % 100),
            ];
        }

        return $lines;
    }

    private function require(bool $valid, string $message): void
    {
        if (! $valid) {
            throw ValidationException::withMessages(['second_business' => $message]);
        }
    }
}
