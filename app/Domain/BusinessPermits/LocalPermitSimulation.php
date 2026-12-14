<?php

namespace App\Domain\BusinessPermits;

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

        return [
            'target_amount_minor' => (int) $payment->amount_minor,
            'collected_total_minor' => (int) $payment->amount_minor,
            'is_fully_collected' => true,
            'is_terminal' => true,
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
        $application = DB::table('business_permit_assessments as assessment')
            ->join('permit_application_rule_pins as pin', 'pin.application_id', '=', 'assessment.application_id')
            ->join('business_permit_applications as application', 'application.id', '=', 'assessment.application_id')
            ->where('assessment.id', $payment->assessment_id)->whereNotNull('pin.pilot_activation_id')
            ->first(['pin.revision_id', 'application.fee_sku']);
        if (! $application || ! self::checkoutPolicy((int) $application->revision_id, $application->fee_sku)
            || $payment->currency !== 'PHP' || ! in_array((int) $payment->amount_minor, [500, 750], true)) {
            throw new RuntimeException('This payment is outside the local permit simulation.');
        }

        return 'SIM-R16-'.$payment->id;
    }
}
