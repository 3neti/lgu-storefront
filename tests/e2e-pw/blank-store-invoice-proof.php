<?php

use App\Domain\BusinessPermits\PermitOrderWorkflow;
use App\Domain\BusinessPermits\PilotActivation;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

require __DIR__.'/../../vendor/autoload.php';
require_once __DIR__.'/permit-recording-database-guard.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

if (! $app->environment('testing')
    || ! isPermitRecordingDatabase(DB::connection()->getDriverName(), DB::connection()->getDatabaseName())
    || app(PilotActivation::class)->current()) {
    throw new RuntimeException('Expected the disposable recording database and inactive pilot.');
}

$applicationId = (int) $argv[1];
$expected = (int) $argv[2];
$assessment = DB::table('business_permit_assessments')->where('application_id', $applicationId)->sole();
$order = app(PermitOrderWorkflow::class)->existing($assessment->id, $assessment->approved_hash);
$invoice = $order->invoices()->sole();
$items = $invoice->items()->get();
$snapshot = json_decode($assessment->snapshot_data, true, flags: JSON_THROW_ON_ERROR);
$minor = fn ($amount) => (int) round((float) $amount * 100);

if ($minor($assessment->submitted_total) !== $expected || $invoice->state !== 'paid'
    || $minor($invoice->grand_total) !== $expected || $minor($order->grand_total) !== $expected
    || $items->map(fn ($item) => [$item->name, $minor($item->total)])->sort()->values()->all()
        !== collect($snapshot['lines'])->map(fn ($line) => [$line['description'], $minor($line['amount'])])->sort()->values()->all()) {
    throw new RuntimeException('The approved assessment, Bagisto order, and invoice do not reconcile.');
}

echo "PASS: The approved assessment, Bagisto order, and paid invoice lines reconcile.\n";
