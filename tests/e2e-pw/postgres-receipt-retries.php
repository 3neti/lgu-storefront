<?php

use App\Domain\BusinessPermits\PilotActivation;
use App\Domain\BusinessPermits\PermitReconciliationReport;
use App\Domain\BusinessPermits\TreasuryWorkflow;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;

require __DIR__.'/../../vendor/autoload.php';
require_once __DIR__.'/permit-recording-database-guard.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$connection = DB::connection();
if (! $app->environment('testing') || $connection->getDriverName() !== 'pgsql'
    || ! isPermitRecordingDatabase('pgsql', $connection->getDatabaseName())
    || $connection->getDatabaseName() !== getenv('LGU_RECORDING_DB') || app(PilotActivation::class)->current()) {
    throw new RuntimeException('Use a disposable PostgreSQL rehearsal database with the pilot inactive.');
}

$application = (int) $argv[1];
$number = $argv[2];
$date = $argv[3];
$assessment = DB::table('business_permit_assessments')->where('application_id', $application)->where('status', 'approved')->sole();
$payment = DB::table('business_permit_payment_requests')->where('assessment_id', $assessment->id)->where('status', 'provider_confirmed')->sole();
$collection = DB::table('business_permit_collections')->where('payment_id', $payment->id)->sole();
$receipts = DB::table('business_permit_receipts')->where('collection_id', $collection->id);

if (isset($argv[4])) {
    DB::selectOne("select set_config('application_name', ?, false)", [$argv[4]]);
    $receipt = app(TreasuryWorkflow::class)->recordReceipt($payment->id, $number, $date, $collection->recorded_by, $collection->recorded_by_name);
    echo $receipt.PHP_EOL;

    return;
}

if ((int) $payment->amount_minor !== 30000 || $receipts->exists()) {
    throw new RuntimeException('Expected an unreceipted ₱300.00 collection.');
}

$prefix = 'lgu-receipt-'.bin2hex(random_bytes(6));
$workers = array_map(fn (int $index) => new Process([PHP_BINARY, __FILE__, (string) $application, $number, $date, $prefix.'-'.$index], timeout: 20), [1, 2]);
try {
    // Both independent sessions must contend on the payment row before either can insert a receipt.
    DB::transaction(function () use ($payment, $workers, $prefix) {
        DB::table('business_permit_payment_requests')->where('id', $payment->id)->lockForUpdate()->sole();
        foreach ($workers as $worker) {
            $worker->start();
        }
        for ($attempt = 0; $attempt < 80; $attempt++) {
            DB::selectOne('select pg_stat_clear_snapshot()');
            $waiting = DB::table('pg_stat_activity')->where('application_name', 'like', $prefix.'-%')->where('wait_event_type', 'Lock')->count();
            if ($waiting === 2) {
                return;
            }
            usleep(100000);
        }
        throw new RuntimeException('Both receipt writers did not reach the PostgreSQL lock.');
    });

    $receiptIds = [];
    foreach ($workers as $worker) {
        if ($worker->wait() !== 0 || ! ctype_digit(trim($worker->getOutput()))) {
            throw new RuntimeException('Receipt worker failed: '.$worker->getErrorOutput().$worker->getOutput());
        }
        $receiptIds[] = (int) trim($worker->getOutput());
    }
    $receipt = $receipts->sole();
    if ($receiptIds !== [(int) $receipt->id, (int) $receipt->id] || $receipt->receipt_number !== $number
        || (int) $receipt->amount_minor !== 30000 || ! DB::table('business_permit_collections')->where('id', $collection->id)->value('receipt_completed_at')) {
        throw new RuntimeException('Concurrent PostgreSQL retries did not preserve a single reconciled receipt.');
    }
    $report = app(PermitReconciliationReport::class);
    $row = $report->paginate()->getCollection()->firstWhere('id', $application);
    if (! $row?->paid_invoice || ! $row->expects_invoice || $report->paginate(true)->total() !== 0) {
        throw new RuntimeException('The PostgreSQL reconciliation report did not show a paid, fully receipted application.');
    }
    echo "PASS: Two concurrent PostgreSQL retries returned receipt #{$receipt->id}; one ₱300.00 receipt was recorded.\n";
} finally {
    foreach ($workers as $worker) {
        if ($worker->isRunning()) {
            $worker->stop();
        }
    }
}
