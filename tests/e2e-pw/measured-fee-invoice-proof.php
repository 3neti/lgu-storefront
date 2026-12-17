<?php

use App\Domain\BusinessPermits\PermitOrderWorkflow;
use App\Domain\BusinessPermits\PermitRulePin;
use App\Domain\BusinessPermits\PilotActivation;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$require = function (bool $valid, string $evidence): void {
    if (! $valid) {
        throw new RuntimeException('Measured-fee rehearsal evidence differs: '.$evidence);
    }
};
$database = DB::connection()->getDatabaseName();
$require($app->environment('testing') && preg_match('/\Algu_recording_[a-f0-9]{12}\z/', $database)
    && $database === getenv('LGU_RECORDING_DB') && ! app(PilotActivation::class)->current(), 'disposable database and inactive pilot');

$id = (int) $argv[1];
$scenario = json_decode($argv[2], true, flags: JSON_THROW_ON_ERROR);
$requiredAnswers = ['employee_count' => $scenario['employeeCount'], 'floor_area_m2' => $scenario['area']];

$declaration = DB::table('permit_declarations')->where('application_id', $id)->sole();
$signed = json_decode($declaration->declaration, true, flags: JSON_THROW_ON_ERROR);
$require(array_intersect_key($signed['answers'], $requiredAnswers) == $requiredAnswers, 'signed inputs');
$signatureHash = hash('sha256', base64_decode($declaration->signature_png, true));
$require(hash('sha256', $declaration->declaration.$signatureHash) === $declaration->fingerprint, 'declaration hash');

$assessment = DB::table('business_permit_assessments')->where('application_id', $id)->sole();
$snapshot = json_decode($assessment->snapshot_data, true, flags: JSON_THROW_ON_ERROR);
$evidence = $snapshot['fixed_business_fees']['measured_fee_evidence'];
$pin = app(PermitRulePin::class)->find($id);
$require($pin['measured_fee_evidence'] === $evidence && $evidence['inputs'] === $requiredAnswers
    && $evidence['question_fingerprint'] === $signed['question_fingerprint'], 'frozen signed inputs');
$area = $evidence['calculations']['component:floor-area'];
$require($area['band']['min'] === $scenario['bandMin'] && $area['amount_minor'] === $scenario['areaFeeMinor'], 'floor-area band and fee');
$require($evidence['calculations']['component:occupation']['amount_minor'] === $scenario['employeeFeeMinor'], 'employee fee');
$activities = $scenario['activityChargesMinor'] ?? null;
$lineCount = 3;
if ($activities) {
    $activitySkus = array_keys($activities);
    $require([$signed['sku'], $signed['second_business']] === $activitySkus && $pin['businesses'] === $activitySkus,
        'both signed and pinned activities');
    $expectedCharges = ['component:occupation' => $scenario['employeeFeeMinor'], 'component:floor-area' => $scenario['areaFeeMinor']];
    foreach ($activities as $sku => $amount) {
        $expectedCharges['component:base@'.$sku] = $amount;
    }
    $require(array_column($evidence['calculations'], 'amount_minor', 'id') === $expectedCharges
        && $area['scope'] === 'per_premises' && $evidence['calculations']['component:occupation']['scope'] === 'per_application',
        'two activity charges and one of each shared charge');
    $lineCount = count($expectedCharges);
}
$require($assessment->status === 'approved' && $assessment->approved_hash === hash('sha256', $assessment->snapshot_data), 'approved assessment hash');

$payment = DB::table('business_permit_payment_requests')->where('assessment_id', $assessment->id)->sole();
$total = $scenario['totalMinor'];
$require($payment->status === 'provider_confirmed' && $payment->attempt_reference === 'SIMULATED-PAYMENT'
    && (int) $payment->amount_minor === $total && (int) $payment->provider_collected_minor === $total
    && $payment->assessment_hash === $assessment->approved_hash, 'simulated payment');

$order = app(PermitOrderWorkflow::class)->existing($assessment->id, $assessment->approved_hash);
$invoice = $order->invoices()->sole();
$minor = fn ($amount) => (int) round((float) $amount * 100);
$lines = fn ($items) => $items->mapWithKeys(fn ($item) => [$item->name => $minor($item->total)])->sortKeys()->all();
$approvedLines = collect($snapshot['lines'])->mapWithKeys(fn ($line) => [$line['description'] => $minor($line['amount'])])->sortKeys()->all();
$require(count($approvedLines) === $lineCount && $order->items->count() === $lineCount && $invoice->items->count() === $lineCount
    && $lines($order->items) === $approvedLines && $lines($invoice->items) === $approvedLines, 'order and invoice lines');
$require($invoice->state === 'paid' && $minor($invoice->grand_total) === $total
    && $minor($order->grand_total) === $total && $minor($assessment->submitted_total) === $total, 'assessment, order and invoice totals');

echo json_encode([
    'application' => $id, 'signed' => $requiredAnswers, 'declaration_hash' => $declaration->fingerprint,
    'assessment' => ['id' => $assessment->id, 'hash' => $assessment->approved_hash, 'revision' => $pin['revision_id'],
        'lines_minor' => $approvedLines, 'total_minor' => $total],
    'payment' => ['id' => $payment->id, 'requested_minor' => (int) $payment->amount_minor,
        'confirmed_minor' => (int) $payment->provider_collected_minor, 'reference' => $payment->attempt_reference],
    'order' => ['id' => $order->id, 'total_minor' => $minor($order->grand_total)],
    'invoice' => ['id' => $invoice->id, 'state' => $invoice->state, 'total_minor' => $minor($invoice->grand_total)],
] + ($activities ? ['activities' => array_keys($activities)] : []), JSON_THROW_ON_ERROR);
