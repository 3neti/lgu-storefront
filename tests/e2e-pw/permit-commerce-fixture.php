<?php

use App\Domain\BusinessPermits\PaymentWorkflow;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\Support\PermitCommerceProof;
use Webkul\Customer\Models\Customer;

require __DIR__.'/../../vendor/autoload.php';

$database = getenv('DB_DATABASE') ?: '';
if (getenv('APP_ENV') !== 'testing' || ! preg_match('/\Algu_recording_[a-f0-9]{12}\z/', $database)) {
    throw new RuntimeException('The commerce proof requires a disposable recording database.');
}
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
if (DB::connection()->getDatabaseName() !== $database) {
    throw new RuntimeException('The commerce proof database does not match the recording database.');
}
$proof = app(PermitCommerceProof::class);
if (($argv[1] ?? null) === 'invoice') {
    $invoice = $proof->invoice((int) $argv[2], (int) $argv[3]);
    echo json_encode(['id' => $invoice->id, 'total' => $invoice->grand_total], JSON_THROW_ON_ERROR);

    return;
}
if (($argv[1] ?? null) !== 'seed') {
    throw new RuntimeException('Unknown commerce proof operation.');
}
$accounts = [];
foreach (['owner', 'other'] as $key) {
    $accounts[$key] = Customer::factory()->create([
        'email' => "commerce-{$key}@recording.test", 'password' => Hash::make('RecordingOnly2026!'), 'status' => 1, 'is_verified' => 1,
    ]);
}
$fixture = require __DIR__.'/../Fixtures/bpls-assessment.php';
foreach ($fixture['lines'] as $sku => $minor) {
    $proof->setCataloguePrice($sku, $minor);
}
$id = $proof->assess($accounts['owner'], $fixture['lines']);
$proof->setCataloguePrice('FEE-ENGINEERING-CERTIFICATE', 20_000);
$order = $proof->order($id);
$staff = DB::table('business_permit_assessments')->where('id', $id)->value('prepared_by');
$payment = app(PaymentWorkflow::class)->prepare($id, $staff);
echo json_encode([
    'payment' => $payment, 'order' => $order->id, 'adminOrderUrl' => route('admin.sales.orders.view', $order->id, false),
    'customerOrderUrl' => route('shop.customers.account.orders.view', $order->id, false),
], JSON_THROW_ON_ERROR);
