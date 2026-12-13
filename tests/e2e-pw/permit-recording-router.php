<?php

use App\Domain\BusinessPermits\XChangePartnerClient;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use SimpleSoftwareIO\QrCode\Generator;

if (php_sapi_name() !== 'cli-server' || getenv('APP_ENV') !== 'testing' || ! preg_match('/\Algu_recording_[a-f0-9]{12}\z/', getenv('DB_DATABASE') ?: '')) {
    http_response_code(403);
    exit('This router is restricted to a disposable local recording database.');
}

if ($_SERVER['REQUEST_URI'] === '/__recording_identity') {
    header('Content-Type: text/plain');
    echo getenv('DB_DATABASE');

    return true;
}

$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$public = realpath(__DIR__.'/../../public');
$file = realpath($public.$path);
if ($path !== '/' && $file && str_starts_with($file, $public.DIRECTORY_SEPARATOR) && is_file($file)) {
    return false;
}

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
if (config('database.default') !== 'mysql' || config('database.connections.mysql.database') !== getenv('DB_DATABASE')) {
    throw new RuntimeException('The recording server is not connected to the disposable database.');
}
$app->singleton(XChangePartnerClient::class, fn () => new class extends XChangePartnerClient
{
    public function enabled(): bool
    {
        return true;
    }

    public function issue(object $payment, string $secret): string
    {
        return 'SIMULATED-PAYMENT';
    }

    public function attempt(object $payment, string $code): array
    {
        return ['reference' => 'SIMULATED-PAYMENT', 'expires_at' => now()->addHour()->toIso8601String(), 'image' => base64_encode((string) (new Generator)->format('png')->size(300)->margin(4)->generate('SIMULATED ONLY - NOT A PAYMENT'))];
    }

    public function inquiry(object $payment, string $code): array
    {
        return ['target_amount_minor' => (int) $payment->amount_minor, 'collected_total_minor' => (int) $payment->amount_minor, 'is_fully_collected' => true, 'is_terminal' => true];
    }
});
Http::preventStrayRequests();
$app->handleRequest(Request::capture());
