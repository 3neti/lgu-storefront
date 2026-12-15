<?php

namespace App\Domain\BusinessPermits;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Webkul\Product\Models\Product;

final class FixedBusinessFees
{
    public function __construct(private PermitPricingCalculator $calculator) {}

    public function publish(string $municipality, array $draft, int $actor): int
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
                "$layer.components.*" => 'required|array:label,office,outcome,minor,scope,product_sku',
                "$layer.components.*.label" => 'required|string|max:120',
                "$layer.components.*.office" => 'required|string|max:64',
                "$layer.components.*.outcome" => 'required|in:fixed,no_charge',
                "$layer.components.*.minor" => 'required_if:'.$layer.'.components.*.outcome,fixed|integer|min:1|max:999999999999',
                "$layer.components.*.scope" => 'required|in:per_lob,per_application',
                "$layer.components.*.product_sku" => 'sometimes|required|string|max:80',
            ];
        }
        Validator::make(['rules' => $draft], $rules)->validate();
        $skus = array_keys($draft['skus']);
        $this->require(array_diff($skus, app(PermitCommissioning::class)->skus()) === [], 'Choose active permit products.');
        $this->lines($draft, $skus);
        foreach ($skus as $sku) {
            $this->lines($draft, [$sku]);
        }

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
        $draft = $revision ? json_decode($revision->rules, true, flags: JSON_THROW_ON_ERROR) : [];
        if (! isset($draft['skus'][$sku])) {
            return [];
        }

        return array_intersect_key(app(PermitCommissioning::class)->classificationNames(), $draft['skus']);
    }

    public function pin(BusinessPermitApplication $application, ?string $second): void
    {
        if ($application->status !== ApplicationStatus::Draft && $second === null) {
            return;
        }
        $options = $this->options($application->fee_sku);
        if ($options === [] && $second === null) {
            return;
        }

        $this->require(isset($options[$application->fee_sku])
            && ($second === null || ($second !== $application->fee_sku && isset($options[$second]))), 'Choose a different eligible line of business.');
        $this->require($application->status === ApplicationStatus::Draft, 'The submitted lines of business are frozen.');
        $revision = $this->revision();
        $draft = json_decode($revision->rules, true, flags: JSON_THROW_ON_ERROR);
        $skus = array_values(array_filter([$application->fee_sku, $second]));
        $lines = $this->lines($draft, $skus);
        $snapshot = json_encode([
            'sku' => $application->fee_sku, 'tasks' => [], 'businesses' => $skus,
            'business_labels' => array_map(fn ($sku) => $options[$sku], $skus),
            'fixed_business_lines' => $lines,
        ], JSON_THROW_ON_ERROR);
        DB::table('permit_application_rule_pins')->insert([
            'application_id' => $application->id, 'revision_id' => $revision->id, 'fingerprint' => $revision->fingerprint,
            'effective_rules' => $snapshot, 'effective_hash' => hash('sha256', $snapshot), 'created_at' => now(),
        ]);
    }

    private function revision(): ?object
    {
        $id = config('permit-workflow.fixed_business_revision_id');
        if (! $id) {
            return null;
        }
        $revision = DB::table('permit_rule_revisions')->find($id);
        $this->require($revision && hash_equals($revision->fingerprint, hash('sha256', $revision->rules)), 'The fixed-fee revision is unavailable.');
        $draft = json_decode($revision->rules, true, flags: JSON_THROW_ON_ERROR);
        $this->require(($draft['kind'] ?? null) === 'fixed_business_fees', 'Select a published fixed-business fee revision.');

        return $revision;
    }

    private function lines(array $draft, array $skus): array
    {
        $result = $this->calculator->calculateForBusinesses($draft, $skus);
        $this->require($result['status'] === 'complete' && $result['total_minor'] > 0, 'The selected businesses need a complete positive fixed-fee assessment.');
        $lines = [];
        $names = app(PermitCommissioning::class)->classificationNames();
        foreach ($result['lines'] as $id => $line) {
            $this->require(in_array($line['outcome'], ['fixed', 'no_charge'], true) && strlen($id) <= 160, 'Only fixed and explicit no-charge rules are supported.');
            if ($line['amount_minor'] === 0) {
                continue;
            }
            $sku = $line['business_sku'] ?? $line['rule']['product_sku'] ?? null;
            $this->require($sku && Product::where('sku', $sku)->where('type', 'virtual')->exists(), 'Every payable charge needs a virtual Bagisto product.');
            $minor = $line['amount_minor'];
            $lines['Fixed business fee / '.$id] = [
                'product_sku' => $sku,
                'description' => $line['label'].(isset($line['business_sku']) ? ' · '.($names[$sku] ?? $sku) : ''),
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
