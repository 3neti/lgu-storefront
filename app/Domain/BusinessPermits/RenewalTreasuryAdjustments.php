<?php

namespace App\Domain\BusinessPermits;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use SimpleSoftwareIO\QrCode\Generator;

final class RenewalTreasuryAdjustments
{
    public function __construct(private PaymentWorkflow $payments, private PermitRenewals $renewals) {}

    public function record(int $paymentId, string $sku, int $receiptsMinor, string $reason, int $actorId, string $actorName): int
    {
        $this->requireDevelopment();

        return DB::transaction(function () use ($paymentId, $sku, $receiptsMinor, $reason, $actorId, $actorName) {
            $payment = DB::table('business_permit_payment_requests')->find($paymentId);
            abort_unless($payment, 404);
            $assessment = DB::table('business_permit_assessments')->find($payment->assessment_id);
            $application = BusinessPermitApplication::query()->lockForUpdate()->findOrFail($assessment->application_id);
            abort_unless($application->renews_issuance_id, 404);
            $this->payments->validateCurrent($payment);
            $collection = DB::table('business_permit_collections')->where('payment_id', $paymentId)->first();
            if (! $collection || $payment->status !== 'provider_confirmed' || ! $payment->provider_confirmed_at
                || (int) $payment->provider_target_minor !== (int) $payment->amount_minor
                || (int) $payment->provider_collected_minor !== (int) $payment->amount_minor
                || (int) $collection->amount_minor !== (int) $payment->amount_minor
                || $collection->currency !== $payment->currency || $collection->provider_reference !== $payment->external_reference
                || ! hash_equals($collection->assessment_hash, $payment->assessment_hash)) {
                $this->reject('A confirmed and receipted renewal payment is required.');
            }
            $receipts = ReceiptGroups::complete($collection, $payment);
            if (DB::table('business_permit_authorizations')->where('application_id', $application->id)->exists()
                || DB::table('permit_renewal_treasury_adjustments')->where('application_id', $application->id)->exists()) {
                $this->reject('A Treasury correction must be opened before authorization and can be recorded only once.');
            }

            $pin = app(PermitRulePin::class)->find($application->id);
            $activities = $application->renewalActivities();
            if (! isset($pin['renewal'], $activities[$sku]) || $receiptsMinor < 0 || $receiptsMinor > 999_999_999_999 || blank($reason)) {
                $this->reject('Choose an activity and enter the corrected gross receipts and reason.');
            }
            $revision = DB::table('permit_rule_revisions')->find($pin['revision_id']);
            $rules = json_decode($revision->rules, true, flags: JSON_THROW_ON_ERROR);
            $input = $pin['renewal'];
            if (isset($input['activity_receipts_minor'])) {
                $input['activity_receipts_minor'][$sku] = $receiptsMinor;
            } else {
                $input['declared_receipts_minor'] = $receiptsMinor;
            }
            try {
                [$revised, $lines] = $this->renewals->price($activities, $input, $rules);
            } catch (\DomainException|\InvalidArgumentException $exception) {
                $this->reject($exception->getMessage());
            }
            $originalMinor = (int) $payment->amount_minor;
            $revisedMinor = $revised['total_minor'];
            $delta = $revisedMinor - $originalMinor;
            if ($delta === 0 || $revisedMinor < 0 || $revisedMinor > 999_999_999_999) {
                $this->reject('The correction must produce a different, supported assessment total.');
            }
            $evidence = json_encode([
                'corrected_sku' => $sku, 'gross_receipts_minor' => $receiptsMinor,
                'original_declaration' => $pin['renewal']['declaration_fingerprint'],
                'revision_fingerprint' => $revision->fingerprint, 'receipt_ids' => $receipts->pluck('id')->all(),
                'calculation' => $revised, 'lines' => $lines,
            ], JSON_THROW_ON_ERROR);

            return DB::table('permit_renewal_treasury_adjustments')->insertGetId([
                'payment_id' => $paymentId, 'application_id' => $application->id, 'collection_id' => $collection->id,
                'revision_id' => $revision->id, 'assessment_hash' => $assessment->approved_hash,
                'evidence' => $evidence, 'evidence_hash' => hash('sha256', $evidence),
                'original_minor' => $originalMinor, 'revised_minor' => $revisedMinor, 'delta_minor' => $delta,
                'status' => $delta > 0 ? 'supplement_due' : 'treasury_review',
                'reason' => $reason, 'recorded_by' => $actorId, 'recorded_by_name' => $actorName,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        });
    }

    public function generateQr(int $paymentId, int $actor): void
    {
        $this->requireDevelopment();
        $simulator = $this->simulator();
        DB::transaction(function () use ($paymentId, $actor, $simulator) {
            $adjustment = $this->lock($paymentId);
            if ($adjustment->status === 'supplement_qr_ready') {
                return;
            }
            if ($adjustment->status !== 'supplement_due') {
                $this->reject('This correction has no supplemental payment due.');
            }
            $reference = $simulator->renewalSupplementReference($adjustment);
            DB::table('permit_renewal_treasury_adjustments')->where('id', $adjustment->id)->update([
                'status' => 'supplement_qr_ready', 'simulation_reference' => $reference,
                'qr_requested_by' => $actor, 'updated_at' => now(),
            ]);
        });
    }

    public function reconcile(int $paymentId, int $actor): void
    {
        $this->requireDevelopment();
        $simulator = $this->simulator();
        DB::transaction(function () use ($paymentId, $actor, $simulator) {
            $adjustment = $this->lock($paymentId);
            if ($adjustment->status === 'supplement_confirmed') {
                return;
            }
            if ($adjustment->status !== 'supplement_qr_ready') {
                $this->reject('Generate the supplemental QR before checking payment.');
            }
            $confirmation = $simulator->checkRenewalSupplement($adjustment);
            if (! $confirmation['is_fully_collected'] || $confirmation['target_amount_minor'] !== (int) $adjustment->delta_minor
                || $confirmation['collected_total_minor'] !== (int) $adjustment->delta_minor) {
                $this->reject('The simulated provider did not confirm the exact supplemental amount.');
            }
            DB::table('permit_renewal_treasury_adjustments')->where('id', $adjustment->id)->update([
                'status' => 'supplement_confirmed', 'confirmed_minor' => $confirmation['collected_total_minor'],
                'confirmed_by' => $actor, 'confirmed_at' => now(), 'updated_at' => now(),
            ]);
        });
    }

    public function qr(?object $adjustment): ?string
    {
        if ($adjustment?->status !== 'supplement_qr_ready' || ! app()->environment('local', 'testing')
            || app(PilotActivation::class)->current()) {
            return null;
        }

        return base64_encode((string) (new Generator)->format('png')->size(240)->margin(4)
            ->generate('SIMULATED ONLY - NO PAYMENT: '.$adjustment->simulation_reference));
    }

    public function holdsRelease(int $applicationId): bool
    {
        return DB::table('permit_renewal_treasury_adjustments')->where('application_id', $applicationId)->exists();
    }

    private function lock(int $paymentId): object
    {
        $adjustment = DB::table('permit_renewal_treasury_adjustments')->where('payment_id', $paymentId)->lockForUpdate()->first();
        abort_unless($adjustment, 404);
        $this->payments->validateCurrent(DB::table('business_permit_payment_requests')->find($paymentId));
        if (! hash_equals($adjustment->evidence_hash, hash('sha256', $adjustment->evidence))
            || (int) $adjustment->revised_minor - (int) $adjustment->original_minor !== (int) $adjustment->delta_minor) {
            $this->reject('The correction evidence has changed.');
        }

        return $adjustment;
    }

    private function simulator(): LocalPermitSimulation
    {
        $client = app(XChangePartnerClient::class);
        if (! $client instanceof LocalPermitSimulation || ! $client->enabled()) {
            $this->reject('Supplemental QR Ph is available only with the local simulator.');
        }

        return $client;
    }

    private function requireDevelopment(): void
    {
        abort_unless(app()->environment('local', 'testing'), 404);
        abort_if(app(PilotActivation::class)->current(), 409);
    }

    private function reject(string $message): never
    {
        throw ValidationException::withMessages(['treasury_correction' => $message]);
    }
}
