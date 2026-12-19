<?php

use App\Domain\BusinessPermits\FixedBusinessFees;
use App\Domain\BusinessPermits\PermitCommissioning;
use App\Domain\BusinessPermits\PermitPdfTemplates;
use App\Domain\BusinessPermits\PermitQuestionRevisions;
use App\Domain\BusinessPermits\PilotActivation;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\Console\Output\ConsoleOutput;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$database = DB::connection()->getDatabaseName();
$manifest = $argv[2] ?? '';
$output = getenv('PERMIT_RECORDING_DIR');
if (! $app->environment('testing') || ! preg_match('/\Algu_recording_[a-f0-9]{12}\z/', $database)
    || $database !== getenv('LGU_RECORDING_DB') || ! is_file($manifest) || ! $output || ! is_dir($output)) {
    throw new RuntimeException('Use a disposable ACME recording store and its original manifest.');
}

$operation = $argv[1] ?? '';
$runBootstrap = fn () => Artisan::call('lgu:bootstrap', ['--manifest' => $manifest, '--no-interaction' => true], new ConsoleOutput);
if ($operation === 'interrupt') {
    DB::listen(function (QueryExecuted $query) {
        if (str_starts_with(strtolower($query->sql), 'insert into `lgu_bootstrap_state`')) {
            fwrite(STDOUT, "Rehearsal interruption immediately after database claim.\n");
            exit(75);
        }
    });
    $runBootstrap();
    throw new RuntimeException('The bootstrap did not reach the database claim interruption.');
}

$state = DB::table('lgu_bootstrap_state')->sole();
$keyHash = hash('sha256', config('app.key'));
if ($state->instance_key !== 'acme-local' || ! hash_equals($state->key_hash, $keyHash)) {
    throw new RuntimeException('The ACME instance identity or application key changed.');
}
if ($operation === 'verify-interrupted') {
    $tables = array_map(fn ($row) => array_values((array) $row)[0], DB::select('show full tables'));
    if ($state->seeded_at || $tables !== ['lgu_bootstrap_state']) {
        throw new RuntimeException('Expected the original claim with no migrations or seed data yet.');
    }
    echo "Verified the interrupted claim remained intact.\n";

    return;
}
if ($operation !== 'upgrade' || ! $state->seeded_at || app(PilotActivation::class)->current()) {
    throw new RuntimeException('The ACME store must be bootstrapped and the live pilot inactive.');
}

$snapshot = function (): array {
    $admin = DB::table('admins')->where('email', 'preparer@recording.test')->sole();
    $settings = app(PermitCommissioning::class)->settings();
    $workflow = json_decode($settings->published, true, flags: JSON_THROW_ON_ERROR)['default']['definition_id'];
    $definition = DB::table('permit_workflow_definitions')->find($workflow);
    $questions = app(PermitQuestionRevisions::class)->selected();
    $fees = DB::table('permit_rule_revisions')->find(app(FixedBusinessFees::class)->selectedId());
    $template = app(PermitPdfTemplates::class)->active();
    $authorization = DB::table('business_permit_authorizations')->whereNotNull('released_at')->sole();
    $issuance = DB::table('business_permit_issuances')->where('authorization_id', $authorization->id)->sole();
    $receipt = DB::table('business_permit_receipts')->find($authorization->receipt_id);
    $pin = DB::table('permit_application_rule_pins')->where('application_id', $authorization->application_id)->sole();
    $pdf = base64_decode($issuance->pdf_base64, true);
    if (! $definition || ! $questions || ! $fees || ! $template || ! $receipt || ! $pdf
        || hash('sha256', $pdf) !== $issuance->pdf_hash || app(PilotActivation::class)->current()) {
        throw new RuntimeException('The commissioned ACME evidence is incomplete or inconsistent.');
    }

    return [
        'app_key_hash' => hash('sha256', config('app.key')),
        'admin' => ['id' => $admin->id, 'email' => $admin->email, 'role_id' => $admin->role_id, 'password_fingerprint' => hash('sha256', $admin->password)],
        'selections' => [
            'workflow' => [$definition->id, $definition->definition_hash],
            'questions' => [$questions->id, $questions->fingerprint],
            'fees' => [$fees->id, $fees->fingerprint],
            'template' => [$template->id, $template->background_hash, $template->field_map_hash],
        ],
        'application' => ['id' => $authorization->application_id, 'revision' => $pin->revision_id, 'pin_hash' => $pin->effective_hash],
        'receipt' => ['number' => $receipt->receipt_number, 'amount_minor' => (int) $receipt->amount_minor],
        'permit' => ['number' => $issuance->permit_number, 'pdf_hash' => $issuance->pdf_hash, 'verification_reference' => $issuance->verification_reference, 'released_at' => $authorization->released_at],
    ];
};

$column = 'acme_rehearsal_reference';
if (Schema::hasColumn('business_permit_issuances', $column)) {
    throw new RuntimeException('The forward migration was applied before the baseline.');
}
$before = $snapshot();
app('migrator')->path(base_path('tests/Fixtures/bootstrap-upgrade'));
if ($runBootstrap() !== 0 || ! Schema::hasColumn('business_permit_issuances', $column)
    || ! DB::table('migrations')->where('migration', '2026_12_19_230000_add_acme_rehearsal_reference_to_permit_issuances')->exists()) {
    throw new RuntimeException('The bootstrap did not apply the expected forward migration.');
}
$after = $snapshot();
if ($before !== $after || $before['receipt']['amount_minor'] !== 30000 || $before['app_key_hash'] !== $keyHash
    || $state->seeded_at !== DB::table('lgu_bootstrap_state')->sole()->seeded_at
    || ! hash_equals($after['permit']['pdf_hash'], hash_file('sha256', $output.'/Staff workflow permit.pdf'))) {
    throw new RuntimeException('The upgraded store did not preserve the original ACME evidence.');
}
file_put_contents($output.'/ACME bootstrap recovery and upgrade audit.json', json_encode([
    'instance' => $state->instance_key,
    'manifest_sha256' => hash_file('sha256', $manifest),
    'interruption' => 'After the database claim and before migrations',
    'migration' => '2026_12_19_230000_add_acme_rehearsal_reference_to_permit_issuances',
    'before' => $before,
    'after' => $after,
    'live_pilot_active' => false,
], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT).PHP_EOL);
echo "Verified the forward migration preserved the app key, Admin, selections, receipt, and issued permit.\n";
