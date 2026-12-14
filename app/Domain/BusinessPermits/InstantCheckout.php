<?php

namespace App\Domain\BusinessPermits;

use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class InstantCheckout
{
    public function __construct(
        private ApplicationWorkflow $applications,
        private AssessmentWorkflow $assessments,
        private PaymentWorkflow $payments,
        private TreasuryWorkflow $treasury,
        private PermitReleaseWorkflow $release,
        private PermitIssuanceWorkflow $issuance,
    ) {}

    public static function policy(string $sku, ?int $activationId = null): ?array
    {
        if ($activationId !== null) {
            return app(PilotActivation::class)->policy($activationId, $sku);
        }

        $policy = config('permit-workflow.instant', [])[$sku] ?? null;
        $selection = app(PermitCommissioning::class)->selection($sku);
        if ($selection === null) {
            return $policy;
        }
        if ($selection['mode'] !== 'self_service') {
            return null;
        }
        if (! $policy || (int) ($policy['definition_id'] ?? 0) !== (int) $selection['definition_id']) {
            throw ValidationException::withMessages(['instant' => 'The published checkout policy is unavailable.']);
        }

        return $policy;
    }

    public static function validatePolicy(array $policy): array
    {
        return Validator::make($policy, [
            'definition_id' => 'required|integer|min:1',
            'amount' => ['required', 'string', 'regex:/\A(?:0|[1-9][0-9]{0,9})\.[0-9]{2}\z/', 'numeric', 'gt:0'],
            'authority' => 'required|string|max:120',
            'municipality' => 'required|string|max:100',
            'signatory_name' => 'required|string|max:100',
            'signatory_title' => 'required|string|max:100',
            'heading' => 'required|string|max:80',
            'statement' => 'required|string|max:500',
            'receipt_heading' => 'required|string|max:100',
            'pool' => 'required|alpha_dash:ascii|max:64',
            'permit_prefix' => 'required|regex:/\A[A-Z0-9-]{1,30}\z/',
            'valid_days' => 'required|integer|min:1|max:366',
            'system_actor' => 'sometimes|required|in:municipal-permit-system',
            'preparer' => 'required_without:system_actor|prohibited_if:system_actor,municipal-permit-system|integer|min:1|different:verifier,approver',
            'verifier' => 'required_without:system_actor|prohibited_if:system_actor,municipal-permit-system|integer|min:1|different:approver',
            'approver' => 'required_without:system_actor|prohibited_if:system_actor,municipal-permit-system|integer|min:1',
        ])->validate();
    }

    public function begin(int $applicationId, int $customerId, string $customerName): int
    {
        return DB::transaction(function () use ($applicationId, $customerId, $customerName) {
            $application = BusinessPermitApplication::query()->lockForUpdate()->findOrFail($applicationId);
            abort_unless($application->customer_id === $customerId, 404);
            $existing = DB::table('permit_instant_checkouts')->where('application_id', $applicationId)->first();
            if ($existing) {
                return $existing->payment_id;
            }
            $pin = app(PermitRulePin::class)->find($applicationId);
            $policy = self::validatePolicy(self::policy($application->fee_sku, $pin['pilot_activation_id'] ?? null) ?? []);
            $definition = DB::table('permit_workflow_definitions')->find($policy['definition_id']);
            $this->require($definition && $definition->published_at && $definition->workflow === 'instant_permit', 'An authorized instant definition is required.');
            $system = isset($policy['system_actor']);
            $this->require($system === ((int) $definition->version >= 2), 'Select the instant definition that matches the configured actor.');
            $actors = [];
            foreach (['preparer', 'verifier', 'approver'] as $role) {
                if (! $system) {
                    $this->require(DB::table('admins')->where('id', $policy[$role])->where('status', true)->exists(), 'An automation account is unavailable.');
                    $policy[$role] = (int) $policy[$role];
                }
                $actors[$role] = $system ? PermitSystemActor::ID : $policy[$role];
            }
            $name = $system ? PermitSystemActor::NAME : 'Instant checkout automation';
            $this->require($this->availableStock($policy['pool'])->exists(), 'Official receipt stock is unavailable.');
            $this->applications->submit($applicationId, $customerId, $customerName);
            $pin = app(PermitRulePin::class)->find($applicationId);
            if ($pin) {
                $amount = explode('.', $policy['amount']);
                $this->require($pin['tasks'] === [] && $pin['total_minor'] === (int) $amount[0] * 100 + (int) $amount[1]
                    && $pin['authority'] === $policy['authority'], 'The instant fee and authority must match the pinned rules.');
            }
            if ($system) {
                app(PermitSystemActor::class)->authorize($applicationId, $policy);
            }
            $this->applications->review($applicationId, ApplicationStatus::UnderReview, $actors['preparer'], $name, null);
            $this->applications->review($applicationId, ApplicationStatus::Reviewed, $actors['preparer'], $name, $policy['authority']);
            $assessment = $this->assessments->start($applicationId, $actors['preparer'], $name);
            $this->assessments->addLine($assessment, ['description' => $application->fee_name, 'amount' => $policy['amount'], 'source_reference' => $policy['authority']], $actors['preparer'], $name);
            $this->assessments->submit($assessment, $actors['preparer'], $name);
            $this->assessments->verify($assessment, $actors['verifier'], $name);
            $this->assessments->approve($assessment, $actors['approver'], $name);
            $payment = $this->payments->prepare($assessment, $actors['preparer']);
            $snapshot = json_encode($policy, JSON_THROW_ON_ERROR);
            DB::table('permit_instant_checkouts')->insert([
                'application_id' => $applicationId, 'payment_id' => $payment, 'policy' => $snapshot, 'policy_hash' => hash('sha256', $snapshot),
            ]);

            return $payment;
        });
    }

    public function process(int $applicationId): void
    {
        $checkout = DB::table('permit_instant_checkouts')->where('application_id', $applicationId)->firstOrFail();
        if ($checkout->fulfilled_at) {
            return;
        }
        $this->require(hash_equals($checkout->policy_hash, hash('sha256', $checkout->policy)), 'The checkout policy has changed.');
        $policy = json_decode($checkout->policy, true, flags: JSON_THROW_ON_ERROR);
        $system = ($policy['system_actor'] ?? null) === PermitSystemActor::KEY;
        $actor = $system ? PermitSystemActor::ID : (int) $policy['approver'];
        if ($system) {
            app(PermitSystemActor::class)->requireAuthorization($applicationId, $checkout->policy_hash);
        }
        $payment = DB::table('business_permit_payment_requests')->find($checkout->payment_id);
        if ($payment->status === 'awaiting_payment') {
            $this->payments->reconcileForStaff($payment->id, $actor);
            $payment = DB::table('business_permit_payment_requests')->find($payment->id);
        }
        $this->require($payment->status !== 'review_required', 'Payment requires review.');
        if ($payment->status !== 'provider_confirmed') {
            return;
        }

        DB::transaction(function () use ($applicationId, $policy, $payment, $actor, $system) {
            $application = BusinessPermitApplication::query()->lockForUpdate()->findOrFail($applicationId);
            $checkout = DB::table('permit_instant_checkouts')->where('application_id', $applicationId)->lockForUpdate()->first();
            if ($checkout->fulfilled_at) {
                return;
            }
            $stock = $this->availableStock($policy['pool'])->orderBy('id')->lockForUpdate()->first();
            $this->require($stock !== null, 'Official receipt stock is exhausted.');
            if (! $system) {
                $this->require(DB::table('admins')->where('id', $actor)->where('status', true)->exists(), 'The automation approver is unavailable.');
            }
            $name = $system ? PermitSystemActor::NAME : 'Instant checkout automation';
            $today = now()->toDateString();
            $this->treasury->recordCollection($payment->id, $actor, $name);
            $receiptId = $this->treasury->recordReceipt($payment->id, $stock->number, $today, $actor, $name, $stock->id);
            DB::table('permit_receipt_stock')->where('id', $stock->id)->update(['receipt_id' => $receiptId]);
            $amount = intdiv((int) $payment->amount_minor, 100).'.'.str_pad((string) ($payment->amount_minor % 100), 2, '0', STR_PAD_LEFT);
            $pdf = Pdf::loadView('business-permits.instant-receipt', compact('policy', 'stock', 'today', 'amount', 'application'))
                ->setOption(['isRemoteEnabled' => false, 'isPhpEnabled' => false])->output();
            $this->require(str_starts_with($pdf, '%PDF-'), 'The receipt could not be rendered.');
            $this->release->authorize($applicationId, $policy['authority'], true, $actor, $name);
            $number = $policy['permit_prefix'].'-'.$applicationId;
            $this->issuance->issue($applicationId, $policy + [
                'permit_number' => $number, 'issued_on' => $today, 'valid_from' => $today,
                'valid_until' => now()->addDays((int) $policy['valid_days'] - 1)->toDateString(), 'issue_confirmed' => true,
            ], $actor, $name);
            $this->release->release($applicationId, $number, $application->owner_name, $actor, $name);
            DB::table('permit_instant_checkouts')->where('application_id', $applicationId)->update([
                'receipt_pdf' => base64_encode($pdf), 'receipt_hash' => hash('sha256', $pdf), 'fulfilled_at' => now(), 'exception' => null,
            ]);
        }, 3);
    }

    public function receipt(int $applicationId): string
    {
        $checkout = DB::table('permit_instant_checkouts')->where('application_id', $applicationId)->whereNotNull('fulfilled_at')->first();
        abort_unless($checkout, 404);
        $pdf = base64_decode($checkout->receipt_pdf, true);
        abort_unless(is_string($pdf) && hash_equals($checkout->receipt_hash, hash('sha256', $pdf)), 409);

        return $pdf;
    }

    private function availableStock(string $pool): Builder
    {
        return DB::table('permit_receipt_stock')->where('pool', $pool)->whereNull('receipt_id')
            ->whereNotExists(fn ($query) => $query->selectRaw('1')->from('business_permit_receipts')->whereColumn('receipt_number', 'permit_receipt_stock.number'));
    }

    private function require(bool $condition, string $message): void
    {
        if (! $condition) {
            throw ValidationException::withMessages(['instant' => $message]);
        }
    }
}
