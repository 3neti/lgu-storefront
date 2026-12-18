<?php

namespace App\Domain\BusinessPermits;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use SimpleSoftwareIO\QrCode\Generator;

class LocalPermitSimulation extends XChangePartnerClient
{
    public static function enabledForLocalStorefront(): bool
    {
        return app()->environment('local') && config('permit-workflow.simulation.enabled')
            && parse_url((string) config('app.url'), PHP_URL_HOST) === 'lgu.test';
    }

    public function renewalCheckoutEnabled(object $assessment): bool
    {
        if (! $this->renewalEnvironmentEnabled() || (int) $assessment->id !== (int) config('permit-workflow.simulation.renewal_assessment_id')
            || $assessment->currency !== 'PHP' || $assessment->status !== 'approved'
            || app(PilotActivation::class)->current() !== null) {
            return false;
        }

        $pin = app(PermitRulePin::class)->find($assessment->application_id);

        return isset($pin['renewal']) && $pin['pilot_activation_id'] === null && $this->supportsRenewalSku($pin['sku']);
    }

    public function buildingCheckoutEnabled(object $assessment): bool
    {
        if (! $this->enabled() || ! app(BuildingPermits::class)->developmentEnabled()
            || $assessment->currency !== 'PHP' || $assessment->status !== 'approved') {
            return false;
        }

        $pin = app(PermitRulePin::class)->find($assessment->application_id);

        return isset($pin['building']) && BuildingPermits::forSku($pin['sku']) !== null && $pin['pilot_activation_id'] === null;
    }

    protected function supportsRenewalSku(string $sku): bool
    {
        return in_array($sku, ['MAYOR-FRESH-FISH-RETAILER', 'MAYOR-EGG-DEALER'], true);
    }

    protected function renewalEnvironmentEnabled(): bool
    {
        return self::enabledForLocalStorefront();
    }

    public static function checkoutPolicy(int $revisionId, string $sku): ?array
    {
        $amounts = ['MAYOR-MANUFACTURER-1' => '5.00', 'MAYOR-MANUFACTURER-2' => '7.50'];
        if (! self::enabledForLocalStorefront() || $revisionId !== (int) config('permit-workflow.simulation.revision_id')
            || ! isset($amounts[$sku])) {
            return null;
        }

        return [
            'definition_id' => (int) config('permit-workflow.simulation.instant_definition_id'),
            'amount' => $amounts[$sku], 'authority' => 'DEV-ONLY-TWO-SKU-PREVIEW',
            'municipality' => 'Test Municipality', 'signatory_name' => 'Test Signatory',
            'signatory_title' => 'Development only', 'heading' => 'TEST Business Permit',
            'statement' => 'Simulated development permit with no municipal authority.',
            'receipt_heading' => 'TEST Official Receipt', 'pool' => 'local-r16-test',
            'permit_prefix' => 'TEST-R16', 'valid_days' => 30, 'system_actor' => 'municipal-permit-system',
        ];
    }

    public static function staffDefinition(int $customerId, string $sku): ?int
    {
        if (! self::enabledForLocalStorefront() || $customerId < 1 || $sku !== 'MAYOR-MANUFACTURER-1') {
            return null;
        }

        $id = $customerId === (int) config('permit-workflow.simulation.staff_customer_id')
            ? config('permit-workflow.simulation.staff_definition_id')
            : Cache::store('database')->get(self::staffScopeKey($customerId));
        $definition = $id ? DB::table('permit_workflow_definitions')->where('workflow', 'staff_permit')->whereNotNull('published_at')
            ->where('id', $id)->value('id') : null;

        return $definition ? (int) $definition : null;
    }

    public static function staffScopeKey(int $customerId): string
    {
        return 'local-permit-rehearsal:staff:'.$customerId;
    }

    public function enabled(): bool
    {
        return self::enabledForLocalStorefront();
    }

    public function issue(object $payment, string $secret): string
    {
        return $this->reference($payment);
    }

    public function attempt(object $payment, string $code): array
    {
        $this->verifyReference($payment, $code);

        return [
            'reference' => $code,
            'expires_at' => now()->addHour()->toIso8601String(),
            'image' => base64_encode((string) (new Generator)->format('png')->size(240)->margin(4)->generate('SIMULATED ONLY - NO PAYMENT: '.$code)),
        ];
    }

    public function inquiry(object $payment, string $code): array
    {
        $this->verifyReference($payment, $code);

        if (str_starts_with($code, 'SIM-RENEWAL-')) {
            $outcome = config('permit-workflow.simulation.renewal_inquiry', 'confirmed');
            if (in_array($outcome, ['pending', 'final_unpaid'], true)) {
                return [
                    'target_amount_minor' => (int) $payment->amount_minor,
                    'collected_total_minor' => 0, 'is_fully_collected' => false,
                    'is_terminal' => $outcome === 'final_unpaid',
                    'cannot_accept_payment' => $outcome === 'final_unpaid',
                ];
            }
        }

        return [
            'target_amount_minor' => (int) $payment->amount_minor,
            'collected_total_minor' => (int) $payment->amount_minor,
            'is_fully_collected' => true,
            'is_terminal' => true,
        ];
    }

    public function renewalSupplementReference(object $adjustment): string
    {
        if (! $this->enabled() || (int) $adjustment->delta_minor <= 0) {
            throw new RuntimeException('The adjustment is outside the local permit simulation.');
        }

        return RenewalTreasuryAdjustments::supplementReference($adjustment);
    }

    public function checkRenewalSupplement(object $adjustment): array
    {
        if ($adjustment->simulation_reference !== $this->renewalSupplementReference($adjustment)) {
            throw new RuntimeException('The supplemental payment reference does not match.');
        }

        return [
            'target_amount_minor' => (int) $adjustment->delta_minor,
            'collected_total_minor' => (int) $adjustment->delta_minor,
            'is_fully_collected' => true,
        ];
    }

    private function verifyReference(object $payment, string $code): void
    {
        if (! hash_equals($this->reference($payment), $code)) {
            throw new RuntimeException('The payment reference is outside the local simulation.');
        }
    }

    private function reference(object $payment): string
    {
        $assessment = DB::table('business_permit_assessments')->find($payment->assessment_id);
        if ($assessment && $this->buildingCheckoutEnabled($assessment)) {
            app(PaymentWorkflow::class)->validateCurrent($payment);

            $sku = app(PermitRulePin::class)->find($assessment->application_id)['sku'];

            $service = BuildingPermits::forSku($sku);

            return 'SIM-'.strtoupper($service->serviceKey()).'-'.$payment->id;
        }
        if ($assessment && $this->renewalCheckoutEnabled($assessment)) {
            app(PaymentWorkflow::class)->validateCurrent($payment);

            return 'SIM-RENEWAL-'.$payment->id;
        }

        $application = DB::table('business_permit_assessments as assessment')
            ->join('business_permit_applications as application', 'application.id', '=', 'assessment.application_id')
            ->leftJoin('permit_application_rule_pins as pin', 'pin.application_id', '=', 'assessment.application_id')
            ->leftJoin('permit_workflow_runs as run', 'run.application_id', '=', 'assessment.application_id')
            ->where('assessment.id', $payment->assessment_id)
            ->first(['pin.revision_id', 'pin.pilot_activation_id', 'application.fee_sku', 'application.customer_id', 'run.definition_id']);
        if ($application && $payment->currency === 'PHP') {
            if ($application->pilot_activation_id && self::checkoutPolicy((int) $application->revision_id, $application->fee_sku)
                && in_array((int) $payment->amount_minor, [500, 750], true)) {
                return 'SIM-R16-'.$payment->id;
            }

            $staffDefinition = self::staffDefinition((int) $application->customer_id, $application->fee_sku);
            if ($application->revision_id === null && $staffDefinition !== null
                && $staffDefinition === (int) $application->definition_id && (int) $payment->amount_minor === 500) {
                return 'SIM-STAFF-'.$payment->id;
            }
        }

        throw new RuntimeException('This payment is outside the local permit simulation.');
    }
}
