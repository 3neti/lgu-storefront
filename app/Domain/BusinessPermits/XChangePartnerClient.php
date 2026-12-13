<?php

namespace App\Domain\BusinessPermits;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use UnexpectedValueException;

class XChangePartnerClient
{
    public function enabled(): bool
    {
        return (bool) config('services.x_change_qr.enabled') && filled(config('services.x_change_qr.base_url')) && filled(config('services.x_change_qr.client_id')) && filled(config('services.x_change_qr.client_secret'));
    }

    public function issue(object $payment, string $secret): string
    {
        $amount = intdiv((int) $payment->amount_minor, 100).'.'.str_pad((string) ((int) $payment->amount_minor % 100), 2, '0', STR_PAD_LEFT);
        $data = $this->request()->withHeader('Idempotency-Key', $payment->issue_key)->post('/api/partner/v1/pay-codes', [
            'voucher_type' => 'payable', 'amount' => $amount, 'target_amount' => $amount, 'currency' => 'PHP', 'purpose' => 'Municipal permit payment', 'count' => 1,
            'cash' => ['amount' => 0, 'currency' => 'PHP', 'settlement_rail' => config('services.x_change_qr.settlement_rail'), 'validation' => ['secret' => $secret]],
            'inputs' => ['fields' => []], 'feedback' => ['email' => null], 'rider' => ['message' => 'Municipal permit payment'],
            'external_reference' => $payment->external_reference, 'metadata' => ['source' => 'municipal-permit'],
        ])->throw()->json('data');
        $code = data_get($data, 'code');
        if (! is_string(data_get($data, 'external_reference')) || ! hash_equals($payment->external_reference, data_get($data, 'external_reference')) || ! is_string($code) || ! preg_match('/\A[A-Za-z0-9-]{1,80}\z/', $code)) {
            throw new UnexpectedValueException('x-change returned an invalid payment reference.');
        }

        return $code;
    }

    /** @return array{reference: string, expires_at: string, image: string} */
    public function attempt(object $payment, string $code): array
    {
        $data = $this->request()->withHeader('Idempotency-Key', $payment->attempt_key)->post('/api/partner/v1/pay-codes/'.$code.'/payment-attempts', [])->throw()->json('data');
        $attempt = data_get($data, 'attempt');
        $reference = data_get($attempt, 'reference');
        $expires = data_get($attempt, 'expires_at');
        $base64 = data_get($attempt, 'qr_code.base64_payload');
        $bytes = is_string($base64) && strlen($base64) <= 1400000 ? base64_decode($base64, true) : false;
        if (! is_string(data_get($data, 'external_reference')) || ! hash_equals($payment->external_reference, data_get($data, 'external_reference'))
            || ! is_string($reference) || $reference === '' || strlen($reference) > 255 || data_get($attempt, 'status') !== 'awaiting_payment'
            || ! is_string($expires) || strtotime($expires) === false || strtotime($expires) <= time()
            || data_get($attempt, 'currency') !== 'PHP' || data_get($attempt, 'qr_code.mime_type') !== 'image/png' || ! is_string($bytes) || ! str_starts_with($bytes, "\x89PNG\r\n\x1a\n")
            || (string) data_get($attempt, 'amount_minor') !== (string) $payment->amount_minor) {
            throw new UnexpectedValueException('x-change returned invalid payment instructions.');
        }

        return ['reference' => $reference, 'expires_at' => $expires, 'image' => $base64];
    }

    /** @return array<string, mixed> */
    public function inquiry(object $payment, string $code): array
    {
        $data = $this->request()->get('/api/partner/v1/pay-codes/'.$code)->throw()->json('data');
        if (! is_array($data) || ! is_string(data_get($data, 'external_reference')) || ! hash_equals($payment->external_reference, data_get($data, 'external_reference'))
            || data_get($data, 'currency') !== 'PHP' || ! is_int(data_get($data, 'collection.target_amount_minor')) || ! is_int(data_get($data, 'collection.collected_total_minor'))
            || ! is_bool(data_get($data, 'collection.is_fully_collected')) || ! is_bool(data_get($data, 'status.is_terminal'))) {
            throw new UnexpectedValueException('x-change returned an invalid payment status.');
        }

        return [...$data['collection'], 'is_terminal' => $data['status']['is_terminal']];
    }

    private function request(): PendingRequest
    {
        if (! $this->enabled()) {
            throw new RuntimeException('QR Ph payment is not configured.');
        }
        $base = rtrim((string) config('services.x_change_qr.base_url'), '/');
        if (! filter_var($base, FILTER_VALIDATE_URL) || parse_url($base, PHP_URL_SCHEME) !== 'https' || parse_url($base, PHP_URL_USER) || parse_url($base, PHP_URL_QUERY) || parse_url($base, PHP_URL_FRAGMENT)) {
            throw new RuntimeException('The x-change endpoint must be a valid HTTPS URL.');
        }
        $response = Http::asForm()->acceptJson()->connectTimeout(5)->timeout(15)->withoutRedirecting()->post($base.'/oauth/token', [
            'grant_type' => 'client_credentials', 'client_id' => config('services.x_change_qr.client_id'), 'client_secret' => config('services.x_change_qr.client_secret'),
            'scope' => 'pay-codes:issue pay-codes:pay pay-codes:read',
        ])->throw();
        $token = $response->json('access_token');
        if (! is_string($token) || $token === '') {
            throw new RuntimeException('x-change authentication failed.');
        }

        return Http::baseUrl($base)->acceptJson()->asJson()->withToken($token)->connectTimeout(5)->timeout(15)->withoutRedirecting();
    }
}
