<?php

namespace App\Domain\BusinessPermits;

use Brick\Math\BigInteger;
use Brick\Math\BigRational;
use Brick\Math\RoundingMode;
use DomainException;
use InvalidArgumentException;

/** Computes a single activity's renewal assessment from an adopted gross receipts amount. */
final class RenewalAssessmentCalculator
{
    /**
     * The schedule uses inclusive centavo bounds and a null upper bound for an open-ended final band.
     * A rate is a rational fraction applied to receipts above its explicit origin.
     *
     * @param  array{code: string, rounding: string, bands: list<array{min_minor: int, max_minor: ?int, base_minor: int, rate?: array{numerator: int, denominator: int, excess_over_minor: int}}>}  $schedule
     * @param  array<string, array{label: string, amount_minor: int}>  $otherFees
     */
    public function calculate(int $receiptsMinor, array $schedule, array $otherFees = []): array
    {
        if ($receiptsMinor < 0) {
            throw new InvalidArgumentException('Adopted gross receipts must be non-negative centavos.');
        }
        if (! is_string($schedule['code'] ?? null) || $schedule['code'] === '' || ($schedule['rounding'] ?? null) !== 'half_up'
            || ! is_array($schedule['bands'] ?? null) || ! array_is_list($schedule['bands']) || $schedule['bands'] === []) {
            throw new InvalidArgumentException('Provide a named renewal tax schedule with bands and explicit half-up rounding.');
        }

        $band = $this->bandFor($receiptsMinor, $schedule['bands']);
        $rawTax = BigRational::of($band['base_minor']);
        if (isset($band['rate'])) {
            $rate = $band['rate'];
            $rawTax = $rawTax->plus(BigRational::of($receiptsMinor - $rate['excess_over_minor'])
                ->multipliedBy($rate['numerator'])->dividedBy($rate['denominator']));
        }
        // Round the complete tax line once. The other fees are already in whole centavos.
        $taxMinor = $rawTax->toScale(0, RoundingMode::HalfUp)->toInt();
        $lines = ['business-tax' => ['label' => 'Business tax', 'amount_minor' => $taxMinor]];
        $total = BigInteger::of($taxMinor);
        foreach ($otherFees as $code => $fee) {
            if (! is_string($code) || $code === '' || isset($lines[$code])
                || ! is_string($fee['label'] ?? null) || $fee['label'] === ''
                || ! is_int($fee['amount_minor'] ?? null) || $fee['amount_minor'] < 0) {
                throw new InvalidArgumentException('Renewal fees need distinct identities, labels and non-negative whole centavos.');
            }

            $lines[$code] = ['label' => $fee['label'], 'amount_minor' => $fee['amount_minor']];
            $total = $total->plus($fee['amount_minor']);
        }

        return [
            'currency' => 'PHP',
            'adopted_receipts_minor' => $receiptsMinor,
            'tax' => [
                'schedule' => $schedule['code'],
                'band' => $band,
                'unrounded_minor' => (string) $rawTax,
                'rounding' => $schedule['rounding'],
                'amount_minor' => $taxMinor,
            ],
            'lines' => $lines,
            'total_minor' => $total->toInt(),
        ];
    }

    private function bandFor(int $receiptsMinor, array $bands): array
    {
        $selected = null;
        $previousMax = null;
        foreach ($bands as $index => $band) {
            $min = $band['min_minor'] ?? null;
            $max = $band['max_minor'] ?? null;
            $base = $band['base_minor'] ?? null;
            if (! is_array($band) || ! is_int($min) || $min < 0 || ! array_key_exists('max_minor', $band)
                || ($max !== null && (! is_int($max) || $max < $min)) || ! is_int($base) || $base < 0) {
                throw new InvalidArgumentException('Each tax band needs valid centavo bounds and a non-negative base amount.');
            }
            if (array_diff_key($band, ['min_minor' => true, 'max_minor' => true, 'base_minor' => true, 'rate' => true])) {
                throw new InvalidArgumentException('A renewal tax band contains unsupported fields.');
            }
            if ($index > 0 && ($previousMax === null || $min - 1 !== $previousMax)) {
                throw new InvalidArgumentException('Renewal tax bands must be ordered and contiguous, with no gaps or overlaps.');
            }
            if (array_key_exists('rate', $band)) {
                $rate = $band['rate'];
                if (! is_array($rate) || ! is_int($rate['numerator'] ?? null) || $rate['numerator'] <= 0
                    || ! is_int($rate['denominator'] ?? null) || $rate['denominator'] <= 0
                    || array_diff_key($rate, ['numerator' => true, 'denominator' => true, 'excess_over_minor' => true])
                    || ! is_int($rate['excess_over_minor'] ?? null) || $rate['excess_over_minor'] < 0 || $rate['excess_over_minor'] > $min) {
                    throw new InvalidArgumentException('A formula band needs a positive rational rate and an excess origin at or below its minimum.');
                }
            }
            if ($receiptsMinor >= $min && ($max === null || $receiptsMinor <= $max)) {
                $selected = $band;
            }
            $previousMax = $max;
        }

        return $selected ?? throw new DomainException('Adopted gross receipts fall outside the renewal tax schedule.');
    }
}
