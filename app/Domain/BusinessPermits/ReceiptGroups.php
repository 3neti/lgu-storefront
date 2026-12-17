<?php

namespace App\Domain\BusinessPermits;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class ReceiptGroups
{
    public const GENERAL = 'general';

    public const RULE = 'regex:/\A[a-z][a-z0-9]*(?:-[a-z0-9]+)*\z/';

    public static function label(string $group): string
    {
        return Str::headline(str_replace('-', ' ', $group));
    }

    /** @return array<string, int> */
    public static function allocate(object $payment): array
    {
        $snapshot = DB::table('business_permit_assessments')->where('id', $payment->assessment_id)->value('snapshot_data');
        $allocations = [];
        foreach (json_decode($snapshot, true, flags: JSON_THROW_ON_ERROR)['lines'] as $line) {
            [$pesos, $centavos] = explode('.', $line['amount']);
            $group = $line['receipt_group'] ?? self::GENERAL;
            $allocations[$group] = ($allocations[$group] ?? 0) + (int) $pesos * 100 + (int) $centavos;
        }
        if (array_sum($allocations) !== (int) $payment->amount_minor) {
            throw ValidationException::withMessages(['receipt' => 'Receipt groups do not reconcile to the confirmed payment.']);
        }
        ksort($allocations, SORT_STRING);

        return $allocations;
    }

    /** @return array<string, int> */
    public static function forCollection(object $collection): array
    {
        return $collection->receipt_allocations === null
            ? [self::GENERAL => (int) $collection->amount_minor]
            : json_decode($collection->receipt_allocations, true, flags: JSON_THROW_ON_ERROR);
    }

    public static function verifyAllocation(object $collection, object $payment): array
    {
        $allocations = self::forCollection($collection);
        if ($allocations !== self::allocate($payment)) {
            throw ValidationException::withMessages(['receipt' => 'The collection allocations differ from the approved assessment.']);
        }

        return $allocations;
    }

    public static function receipts(object $collection): Collection
    {
        return DB::table('business_permit_receipts')->where('collection_id', $collection->id)->whereNull('renewal_adjustment_id')
            ->orderBy('id')->get()->keyBy('receipt_group');
    }

    public static function complete(object $collection, object $payment): Collection
    {
        $allocations = self::verifyAllocation($collection, $payment);
        $receipts = self::receipts($collection);
        if (! $collection->receipt_completed_at || ! self::covers($collection, $allocations, $receipts)) {
            throw ValidationException::withMessages(['receipt' => 'Record the official receipts for all approved groups first.']);
        }

        return $receipts;
    }

    public static function covers(object $collection, array $allocations, Collection $receipts): bool
    {
        if ($receipts->count() !== count($allocations)) {
            return false;
        }
        foreach ($allocations as $group => $amount) {
            $receipt = $receipts->get($group);
            if (! $receipt || (int) ($receipt->amount_minor ?? ($collection->receipt_allocations === null ? $collection->amount_minor : 0)) !== $amount) {
                return false;
            }
        }

        return true;
    }
}
