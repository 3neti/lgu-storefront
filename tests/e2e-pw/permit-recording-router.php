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
if (getenv('PERMIT_RECORDING_PROFILE') === 'instant') {
    $db = \Illuminate\Support\Facades\DB::class;
    $definitionId = $db::table('permit_workflow_definitions')->where('workflow', 'instant_permit')->value('id');
    if (! $definitionId) {
        $repository = $app->make(\App\Domain\BusinessPermits\WorkflowDefinitionRepository::class);
        $definitionId = $repository->storeDraft('browser-test', file_get_contents(app_path('Domain/BusinessPermits/Definitions/instant-permit.v1.yaml')), 1);
        $repository->publish($definitionId, 1);
        $db::table('permit_receipt_stock')->insert(['pool' => 'browser-test', 'number' => 'TEST-001']);
    }
    $policy = [
        'definition_id' => $definitionId, 'amount' => '12.34', 'authority' => 'TEST ONLY',
        'municipality' => 'Test Municipality', 'signatory_name' => 'Test Mayor', 'signatory_title' => 'Mayor',
        'heading' => 'TEST Permit', 'statement' => 'Simulated browser acceptance fixture', 'receipt_heading' => 'TEST Receipt',
        'pool' => 'browser-test', 'permit_prefix' => 'TEST-INSTANT', 'valid_days' => 30,
        'preparer' => 1, 'verifier' => 2, 'approver' => 3,
    ];
    config(['permit-workflow.instant' => array_fill_keys($db::table('products')->where('sku', 'like', 'MAYOR-%')->pluck('sku')->all(), $policy)]);
    if ($path === '/__instant_tick' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        \Illuminate\Support\Facades\Artisan::call('permits:reconcile-instant');
        header('Content-Type: application/json');
        echo json_encode([
            'payments' => $db::table('business_permit_payment_requests')->count(),
            'receipts' => $db::table('business_permit_receipts')->count(),
            'permits' => $db::table('business_permit_issuances')->count(),
            'allocations' => $db::table('permit_receipt_stock')->whereNotNull('receipt_id')->count(),
        ], JSON_THROW_ON_ERROR);

        return true;
    }
}
$app->handleRequest(Request::capture());
