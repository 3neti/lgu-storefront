<?php

use App\Domain\BusinessPermits\FixedBusinessFees;
use App\Domain\BusinessPermits\PilotActivation;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$database = DB::connection()->getDatabaseName();
if (! $app->environment('testing') || ! preg_match('/\Algu_recording_[a-f0-9]{12}\z/', $database)
    || $database !== getenv('LGU_RECORDING_DB') || app(PilotActivation::class)->current()) {
    throw new RuntimeException('Expected an inactive disposable store.');
}
$id = (int) $argv[1];
$pin = DB::table('permit_application_rule_pins')->where('application_id', $id)->sole();
$revision = DB::table('permit_rule_revisions')->find($pin->revision_id);
if (hash('sha256', $pin->effective_rules) !== $pin->effective_hash || $revision->fingerprint !== $pin->fingerprint
    || $revision->fingerprint !== hash('sha256', $revision->rules)) {
    throw new RuntimeException('Pin or revision hash mismatch.');
}
$issued = DB::table('business_permit_issuances as issued')
    ->join('business_permit_authorizations as auth', 'auth.id', '=', 'issued.authorization_id')
    ->where('auth.application_id', $id)->first(['issued.template_snapshot']);
echo json_encode([
    'revision' => $pin->revision_id, 'hash' => $pin->effective_hash,
    'lines' => array_map(fn ($line) => $line + ['amount_minor' => (int) round((float) $line['amount'] * 100)],
        json_decode($pin->effective_rules, true, flags: JSON_THROW_ON_ERROR)['fixed_business_lines']),
    'selected' => app(FixedBusinessFees::class)->selectedId(),
    'template' => $issued ? json_decode($issued->template_snapshot, true, flags: JSON_THROW_ON_ERROR) : null,
], JSON_THROW_ON_ERROR);
