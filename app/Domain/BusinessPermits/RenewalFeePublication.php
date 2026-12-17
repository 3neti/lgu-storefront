<?php

namespace App\Domain\BusinessPermits;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

final class RenewalFeePublication
{
    public function __construct(private PermitRenewals $renewals) {}

    public function example(): array
    {
        $fish = Yaml::parseFile(base_path('tests/Fixtures/renewal-fresh-fish.yaml'));

        return [
            'skus' => [
                'MAYOR-FRESH-FISH-RETAILER' => $fish,
                'MAYOR-EGG-DEALER' => ['schedule' => Yaml::parseFile(base_path('tests/Fixtures/renewal-egg-dealer.yaml'))],
            ],
            'activity_groups' => [
                'MAYOR-EGG-DEALER+MAYOR-FRESH-FISH-RETAILER' => [
                    'premises_fees' => ['solid-waste' => $fish['other_fees']['solid-waste']],
                ],
            ],
        ];
    }

    public function review(string $yaml, array $receipts): array
    {
        try {
            $rules = Yaml::parse($yaml);
            if (! is_array($rules)) {
                throw new \DomainException('Enter a YAML document containing activity schedules.');
            }
            Validator::make(['rules' => $rules], [
                'rules' => 'required|array:skus,activity_groups',
                'rules.skus' => 'required|array',
                'rules.skus.*' => 'required|array:schedule,other_fees',
                'rules.skus.*.schedule' => 'required|array:code,rounding,bands',
                'rules.skus.*.other_fees' => 'sometimes|array',
                'rules.skus.*.other_fees.*' => 'required|array:label,amount_minor',
                'rules.activity_groups' => 'sometimes|array',
                'rules.activity_groups.*' => 'array:premises_fees',
                'rules.activity_groups.*.premises_fees' => 'sometimes|array',
                'rules.activity_groups.*.premises_fees.*' => 'required|array:label,amount_minor',
            ])->validate();

            // Price every schedule and combination, including ones outside the sample selection.
            $names = [];
            $minimums = [];
            foreach ($rules['skus'] as $sku => $rule) {
                if (! preg_match('/\AMAYOR-[A-Z0-9-]{1,70}\z/', $sku)) {
                    throw new \DomainException('Use valid business classification SKUs.');
                }
                $names[$sku] = match ($sku) {
                    'MAYOR-FRESH-FISH-RETAILER' => 'Fresh Fish Retailer',
                    'MAYOR-EGG-DEALER' => 'Egg Dealer',
                    default => $sku,
                };
                $minimums[$sku] = $rule['schedule']['bands'][0]['min_minor'] ?? 0;
                $this->renewals->price([$sku => $names[$sku]], ['declared_receipts_minor' => $minimums[$sku]], $rules);
            }
            foreach ($rules['activity_groups'] ?? [] as $key => $group) {
                $skus = explode('+', $key);
                $activities = array_intersect_key($names, array_flip($skus));
                $canonical = array_keys($activities);
                sort($canonical);
                if (count($canonical) < 2 || implode('+', $canonical) !== $key) {
                    throw new \DomainException('Each activity group must list distinct configured SKUs in alphabetical order, separated by +.');
                }
                foreach (array_keys($group['premises_fees'] ?? []) as $code) {
                    $this->checkFeeCode($code);
                }
                $this->renewals->price($activities, ['activity_receipts_minor' => $minimums], $rules);
            }
            foreach ($rules['skus'] as $rule) {
                foreach (array_keys($rule['other_fees'] ?? []) as $code) {
                    $this->checkFeeCode($code);
                }
            }
            $activities = array_intersect_key($names, $receipts);
            if (! $activities || array_diff_key($receipts, $names)) {
                throw new \DomainException('Enter sample gross receipts for a configured activity or group.');
            }
            [$calculation, $lines] = $this->renewals->price($activities, [
                'declared_receipts_minor' => reset($receipts), 'activity_receipts_minor' => $receipts,
            ], $rules);

            return compact('rules', 'activities', 'calculation', 'lines');
        } catch (ParseException|\DomainException|\InvalidArgumentException|\TypeError $exception) {
            throw ValidationException::withMessages(['rules' => 'Invalid renewal rules or sample. '.$exception->getMessage()]);
        }
    }

    public function workflows()
    {
        return DB::table('permit_workflow_definitions')->where('workflow', 'staff_permit')->whereNotNull('published_at');
    }

    public function publish(int $definitionId, array $rules, int $actor, bool $select = false): int
    {
        $definition = $this->workflows()->find($definitionId);
        if (! $definition) {
            throw ValidationException::withMessages(['workflow' => 'Choose a published staff workflow.']);
        }
        $document = json_encode(['kind' => 'renewal_development', 'definition_id' => $definitionId] + $rules, JSON_THROW_ON_ERROR);
        $key = ['municipality_key' => $definition->municipality_key, 'fingerprint' => hash('sha256', $document)];

        return DB::transaction(function () use ($key, $document, $actor, $select) {
            DB::table('permit_rule_revisions')->insertOrIgnore($key + [
                'rules' => $document, 'published_by' => $actor, 'published_at' => now(),
            ]);
            $id = (int) DB::table('permit_rule_revisions')->where($key)->sole()->id;
            if ($select) {
                DB::table('permit_commissioning_settings')->insertOrIgnore(['id' => 1]);
                DB::table('permit_commissioning_settings')->where('id', 1)->update(['renewal_revision_id' => $id]);
            }

            return $id;
        });
    }

    private function checkFeeCode(string $code): void
    {
        if (! preg_match('/\A[a-z0-9][a-z0-9-]{0,39}\z/', $code)) {
            throw new \DomainException('Fee codes must contain lowercase letters, digits, or hyphens.');
        }
    }
}
