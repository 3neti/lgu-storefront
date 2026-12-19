<?php

namespace App\Domain\BusinessPermits;

use Brick\Math\BigDecimal;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use UnexpectedValueException;

class PaymentWorkflow
{
    public function __construct(private AssessmentWorkflow $assessments, private XChangePartnerClient $client) {}

    public function prepare(int $assessmentId, int $staffId): int
    {
        return DB::transaction(function () use ($assessmentId, $staffId) {
            $assessment = DB::table('business_permit_assessments')->where('id', $assessmentId)->lockForUpdate()->first();
            abort_unless($assessment, 404);
            $this->assessments->assertApprovedSnapshot($assessment);
            if ($assessment->currency !== 'PHP' || ! preg_match('/\A([0-9]+)\.([0-9]{2})\z/', (string) BigDecimal::of($assessment->submitted_total)->toScale(2), $parts)) {
                throw ValidationException::withMessages(['payment' => 'The approved amount is invalid.']);
            }
            $amount = (int) $parts[1] * 100 + (int) $parts[2];
            if ($amount <= 0) {
                throw ValidationException::withMessages(['payment' => 'The approved amount must be positive.']);
            }
            $pin = app(PermitRulePin::class)->find($assessment->application_id);
            $this->requireDevelopmentSimulation($assessment, $pin);
            $orders = app(PermitOrderWorkflow::class);
            if (($fees = $orders->assessmentFees($pin)) !== null) {
                $orders->prepare($assessment, $fees);
            }
            $existing = DB::table('business_permit_payment_requests')->where('assessment_id', $assessmentId)->first();
            if ($existing) {
                $this->ensureMatches($existing, $assessment);

                return $existing->id;
            }

            $id = DB::table('business_permit_payment_requests')->insertGetId([
                'assessment_id' => $assessmentId, 'assessment_hash' => $assessment->approved_hash, 'amount_minor' => $amount, 'currency' => 'PHP', 'status' => 'ready',
                'external_reference' => 'lgu-'.Str::lower((string) Str::ulid()), 'issue_key' => (string) Str::uuid(), 'attempt_key' => (string) Str::uuid(),
                'binding_secret' => Crypt::encryptString((string) random_int(100000, 999999)), 'prepared_by' => $staffId, 'created_at' => now(), 'updated_at' => now(),
            ]);
            $this->record($id, 'prepared', $staffId === PermitSystemActor::ID ? 'system' : 'admin', $staffId);

            return $id;
        });
    }

    public function initiate(int $paymentId, int $customerId): void
    {
        Cache::lock('permit-payment:'.$paymentId, 120)->block(5, function () use ($paymentId, $customerId) {
            $payment = $this->ownedPayment($paymentId, $customerId);
            $this->validateCurrent($payment);
            if ($payment->status !== 'ready') {
                throw ValidationException::withMessages(['payment' => 'A payment attempt already exists or requires review. Do not pay again.']);
            }
            $assessment = DB::table('business_permit_assessments')->find($payment->assessment_id);
            $this->requireDevelopmentSimulation($assessment, app(PermitRulePin::class)->find($assessment->application_id));
            app(PermitOrderWorkflow::class)->checkBeforePayment($assessment);
            if (! $this->client->enabled()) {
                throw ValidationException::withMessages(['payment' => 'QR Ph payment is not configured.']);
            }
            try {
                $code = $payment->pay_code ? Crypt::decryptString($payment->pay_code) : $this->client->issue($payment, Crypt::decryptString($payment->binding_secret));
                if (! $payment->pay_code) {
                    DB::table('business_permit_payment_requests')->where('id', $paymentId)->where('status', 'ready')->update(['pay_code' => Crypt::encryptString($code), 'updated_at' => now()]);
                }
                $attempt = $this->client->attempt($payment, $code);
            } catch (UnexpectedValueException) {
                $this->markForReview($paymentId, $customerId);
                throw ValidationException::withMessages(['payment' => 'Payment instructions require review. Do not pay again.']);
            }
            $payment = $this->ownedPayment($paymentId, $customerId);
            $this->validateCurrent($payment);
            DB::transaction(function () use ($paymentId, $customerId, $attempt) {
                DB::table('business_permit_payment_requests')->where('id', $paymentId)->where('status', 'ready')->update([
                    'status' => 'awaiting_payment', 'attempt_reference' => $attempt['reference'], 'qr_image' => Crypt::encryptString($attempt['image']),
                    'qr_expires_at' => Carbon::parse($attempt['expires_at'])->utc(), 'updated_at' => now(),
                ]);
                $this->record($paymentId, 'qr_created', 'customer', $customerId);
            });
        });
    }

    public function check(int $paymentId, int $customerId): void
    {
        $this->reconcile($paymentId, 'customer', $customerId);
    }

    public function reconcileForStaff(int $paymentId, int $staffId, bool $allowRecovery = true): void
    {
        $this->reconcile($paymentId, $staffId === PermitSystemActor::ID ? 'system' : 'admin', $staffId, allowRecovery: $allowRecovery);
    }

    public function reconcileRenewalCorrection(int $paymentId, int $staffId): void
    {
        $this->reconcileIssuedCorrection($paymentId, $staffId, 'renewal');
    }

    public function reconcileProjectCorrection(int $paymentId, int $staffId, BuildingPermits $service): void
    {
        $this->reconcileIssuedCorrection($paymentId, $staffId, $service::SKU);
    }

    public static function canReturnForCorrection(?object $payment): bool
    {
        return ! $payment
            || ($payment->status === 'ready' && ! $payment->pay_code && ! $payment->attempt_reference)
            || ($payment->status === 'closed_unpaid' && $payment->renewal_correction_started_at
                && $payment->provider_checked_at && ! $payment->provider_confirmed_at
                && (int) $payment->provider_target_minor === (int) $payment->amount_minor
                && $payment->provider_collected_minor !== null && (int) $payment->provider_collected_minor === 0);
    }

    private function reconcileIssuedCorrection(int $paymentId, int $staffId, string $service): void
    {
        abort_unless(app()->environment('local', 'testing'), 404);
        abort_if(app(PilotActivation::class)->current(), 409);
        $this->reconcile($paymentId, 'admin', $staffId, $service);
    }

    private function reconcile(int $paymentId, string $actorType, int $actorId, ?string $correctionService = null, bool $allowRecovery = true): void
    {
        Cache::lock('permit-payment:'.$paymentId, 120)->block(5, function () use ($paymentId, $actorType, $actorId, $correctionService, $allowRecovery) {
            $forCorrection = $correctionService !== null;
            $payment = $this->paymentForActor($paymentId, $actorType, $actorId);
            abort_if(! $allowRecovery && in_array($payment->status, ['review_required', 'provider_confirmed'], true), 401);
            $this->validateCurrent($payment);
            $assessment = DB::table('business_permit_assessments')->find($payment->assessment_id);
            $pin = app(PermitRulePin::class)->find($assessment->application_id);
            if ($forCorrection) {
                $eligible = $correctionService === 'renewal'
                    ? isset($pin['renewal'])
                    : isset($pin['building']) && $pin['sku'] === $correctionService;
                abort_unless($eligible && $payment->attempt_reference && $payment->pay_code, 404);
            }
            if ($payment->status === 'provider_confirmed') {
                DB::transaction(function () use ($payment, $paymentId, $actorType, $actorId) {
                    if (app(PermitOrderWorkflow::class)->invoiceIfLinked($payment)) {
                        $this->record($paymentId, 'invoice_recovered', $actorType, $actorId);
                    }
                });

                return;
            }
            if ($forCorrection && $payment->status === 'closed_unpaid') {
                return;
            }
            $retryReview = $payment->status === 'review_required' && ($forCorrection || $actorType === 'admin');
            if (($payment->status !== 'awaiting_payment' && ! $retryReview) || ! $payment->pay_code) {
                throw ValidationException::withMessages(['payment' => 'Payment status is not available.']);
            }
            $this->requireDevelopmentSimulation($assessment, $pin);
            app(PermitOrderWorkflow::class)->checkBeforePayment($assessment);
            // The existing correction hold timestamp is shared across permit workflows.
            if ($forCorrection && ! $payment->renewal_correction_started_at) {
                DB::transaction(function () use ($paymentId, $actorId, $assessment, $pin) {
                    DB::table('business_permit_payment_requests')->where('id', $paymentId)->update([
                        'renewal_correction_started_at' => now(), 'qr_image' => null, 'updated_at' => now(),
                    ]);
                    $this->record($paymentId, 'renewal_correction_check_started', 'admin', $actorId);
                    if (isset($pin['building'])) {
                        app(StaffWorkflowExecution::class)->recordGuarded((int) $assessment->application_id, 'payment_reconciliation_started', $paymentId);
                    }
                });
            }
            try {
                $collection = $this->client->inquiry($payment, Crypt::decryptString($payment->pay_code));
            } catch (UnexpectedValueException) {
                $this->markForReview($paymentId, $actorId, $actorType);
                throw ValidationException::withMessages(['payment' => 'Payment status requires review. Do not pay again.']);
            }
            $target = $collection['target_amount_minor'];
            $received = $collection['collected_total_minor'];
            $full = $collection['is_fully_collected'];
            // A terminal flag or a locally expired QR alone does not prove the provider has closed the payment.
            if ($forCorrection && $target === (int) $payment->amount_minor && $received === 0 && ! $full
                && $collection['is_terminal'] && ($collection['cannot_accept_payment'] ?? false) === true) {
                DB::transaction(function () use ($paymentId, $actorId, $target, $assessment, $pin) {
                    DB::table('business_permit_payment_requests')->where('id', $paymentId)->update([
                        'status' => 'closed_unpaid', 'qr_image' => null, 'provider_target_minor' => $target,
                        'provider_collected_minor' => 0, 'provider_checked_at' => now(), 'updated_at' => now(),
                    ]);
                    $this->record($paymentId, 'provider_closed_unpaid', 'admin', $actorId);
                    if (isset($pin['building'])) {
                        app(StaffWorkflowExecution::class)->recordGuarded((int) $assessment->application_id, 'payment_closed_unpaid', $paymentId);
                    }
                });

                return;
            }
            if ($target !== (int) $payment->amount_minor || $received < 0 || $received > $target || ($full && $received !== $target) || (! $full && ($received > 0 || $collection['is_terminal']))) {
                DB::transaction(function () use ($paymentId, $actorType, $actorId, $target, $received) {
                    DB::table('business_permit_payment_requests')->where('id', $paymentId)->update(['status' => 'review_required', 'qr_image' => null, 'provider_target_minor' => $target, 'provider_collected_minor' => $received, 'provider_checked_at' => now(), 'updated_at' => now()]);
                    $this->record($paymentId, 'review_required', $actorType, $actorId);
                });

                return;
            }
            if ($full) {
                $payment = $this->paymentForActor($paymentId, $actorType, $actorId);
                $this->validateCurrent($payment);
                DB::transaction(function () use ($paymentId, $actorType, $actorId, $target, $received, $payment) {
                    DB::table('business_permit_payment_requests')->where('id', $paymentId)->where('status', $payment->status)->update(['status' => 'provider_confirmed', 'qr_image' => null, 'provider_target_minor' => $target, 'provider_collected_minor' => $received, 'provider_checked_at' => now(), 'provider_confirmed_at' => now(), 'updated_at' => now()]);
                    $this->record($paymentId, 'provider_confirmed', $actorType, $actorId);
                    $applicationId = DB::table('business_permit_payment_requests as payments')
                        ->join('business_permit_assessments as assessments', 'assessments.id', '=', 'payments.assessment_id')
                        ->where('payments.id', $paymentId)->value('assessments.application_id');
                    app(StaffWorkflowExecution::class)->record((int) $applicationId, 'collect_payment', 'confirmed', $paymentId);
                });
                app(PermitOrderWorkflow::class)->invoiceIfLinked($payment);
            } else {
                DB::transaction(function () use ($paymentId, $actorType, $actorId, $target, $received) {
                    DB::table('business_permit_payment_requests')->where('id', $paymentId)->update(['provider_target_minor' => $target, 'provider_collected_minor' => $received, 'provider_checked_at' => now(), 'updated_at' => now()]);
                    $this->record($paymentId, 'provider_pending', $actorType, $actorId);
                });
            }
        });
    }

    private function paymentForActor(int $paymentId, string $actorType, int $actorId): object
    {
        if ($actorType === 'customer') {
            return $this->ownedPayment($paymentId, $actorId);
        }

        $payment = DB::table('business_permit_payment_requests')->where('id', $paymentId)->first();
        abort_unless($payment, 404);

        return $payment;
    }

    public function ownedPayment(int $paymentId, int $customerId): object
    {
        $payment = DB::table('business_permit_payment_requests as payments')->join('business_permit_assessments as assessments', 'assessments.id', '=', 'payments.assessment_id')
            ->join('business_permit_applications as applications', 'applications.id', '=', 'assessments.application_id')
            ->where('payments.id', $paymentId)->where('applications.customer_id', $customerId)->select('payments.*', 'applications.id as application_id')->first();
        abort_unless($payment, 404);

        return $payment;
    }

    public function validateCurrent(object $payment): void
    {
        abort_if($payment->status === 'superseded', 410, 'This payment request was replaced after a correction.');
        $assessment = DB::table('business_permit_assessments')->where('id', $payment->assessment_id)->first();
        abort_unless($assessment, 404);
        $this->assessments->assertApprovedSnapshot($assessment);
        $this->ensureMatches($payment, $assessment);
    }

    private function requireDevelopmentSimulation(object $assessment, ?array $pin): void
    {
        if (isset($pin['building']) && (! $this->client instanceof LocalPermitSimulation
            || ! $this->client->buildingCheckoutEnabled($assessment))) {
            throw ValidationException::withMessages(['payment' => 'This permit payment requires the development simulator.']);
        }

        if (isset($pin['renewal']) && (! $this->client instanceof LocalPermitSimulation
            || ! $this->client->renewalCheckoutEnabled($assessment))) {
            throw ValidationException::withMessages(['payment' => 'Online payment is unavailable for renewal assessments.']);
        }
    }

    private function ensureMatches(object $payment, object $assessment): void
    {
        if (! hash_equals($payment->assessment_hash, $assessment->approved_hash ?? '') || $payment->currency !== $assessment->currency
            || $assessment->submitted_total === null
            || ! preg_match('/\A([0-9]+)\.([0-9]{2})\z/', (string) BigDecimal::of($assessment->submitted_total)->toScale(2), $parts)
            || (int) $payment->amount_minor !== ((int) $parts[1] * 100 + (int) $parts[2])) {
            throw ValidationException::withMessages(['payment' => 'The payment request no longer matches the approved assessment.']);
        }
    }

    private function markForReview(int $paymentId, int $actorId, string $actorType = 'customer'): void
    {
        DB::transaction(function () use ($paymentId, $actorId, $actorType) {
            DB::table('business_permit_payment_requests')->where('id', $paymentId)->update(['status' => 'review_required', 'qr_image' => null, 'updated_at' => now()]);
            $this->record($paymentId, 'review_required', $actorType, $actorId);
        });
    }

    private function record(int $paymentId, string $action, string $actorType, int $actorId): void
    {
        DB::table('business_permit_payment_events')->insert(['payment_id' => $paymentId, 'action' => $action, 'actor_type' => $actorType, 'actor_id' => $actorId, 'created_at' => now()]);
    }
}
