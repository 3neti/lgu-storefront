<?php

use App\Domain\BusinessPermits\AssessmentWorkflow;
use App\Domain\BusinessPermits\BusinessPermitApplication;
use App\Domain\BusinessPermits\PaymentWorkflow;
use App\Domain\BusinessPermits\PermitIssuanceWorkflow;
use App\Domain\BusinessPermits\PermitReleaseWorkflow;
use App\Domain\BusinessPermits\PilotActivation;
use App\Domain\BusinessPermits\TreasuryWorkflow;
use App\Domain\BusinessPermits\WorkflowDefinitionRepository;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Webkul\Customer\Models\Customer;
use Webkul\User\Models\Admin;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$database = DB::connection()->getDatabaseName();
$output = getenv('PERMIT_RECORDING_DIR');
$mode = $argv[1] ?? '';
if (! $app->environment('testing') || $database !== getenv('LGU_RECORDING_DB')
    || ! preg_match('/\Algu_recording_[a-f0-9]{12}\z/', $database) || ! $output || ! is_dir($output)
    || ! in_array($mode, ['setup', 'verify'], true) || app(PilotActivation::class)->current()) {
    throw new RuntimeException('The renewal rehearsal requires a disposable recording database with the pilot inactive.');
}

Http::preventStrayRequests();

if ($mode === 'setup') {
    $migration = 'database/migrations/2026_12_17_100000_link_business_permit_renewals_to_issued_permits.php';
    if (Artisan::call('migrate', ['--path' => $migration, '--force' => true]) !== 0) {
        throw new RuntimeException(Artisan::output());
    }

    $fixture = DB::transaction(function () {
        $customer = Customer::factory()->create([
            'email' => 'renewal-owner@recording.test', 'first_name' => 'Renewal', 'last_name' => 'Rehearsal',
            'password' => Hash::make('RecordingOnly2026!'), 'status' => true, 'is_verified' => true,
        ]);
        $staff = Admin::query()->whereIn('email', [
            'preparer@recording.test', 'verifier@recording.test', 'approver@recording.test',
        ])->get()->keyBy(fn (Admin $actor) => strstr($actor->email, '@', true));
        $preparer = $staff->get('preparer');
        $verifier = $staff->get('verifier');
        $approver = $staff->get('approver');
        $details = [
            'business_name' => 'TEST ONLY Fresh Fish Renewal',
            'owner_name' => 'Renewal Rehearsal',
            'business_address' => 'TEST ONLY 12 Market Road',
            'nature_of_business' => 'Fresh fish retail',
            'contact_number' => '09000000000',
        ];
        $sku = 'MAYOR-FRESH-FISH-RETAILER';
        $original = BusinessPermitApplication::factory()->create($details + [
            'customer_id' => $customer->id, 'status' => 'reviewed', 'fee_sku' => $sku, 'fee_name' => 'Fresh Fish Retailer',
        ]);
        $assessments = app(AssessmentWorkflow::class);
        $sourceAssessmentId = $assessments->start($original->id, $preparer->id, $preparer->name);
        $assessments->addLine($sourceAssessmentId, ['description' => 'Original fee', 'amount' => '5.00', 'source_reference' => 'Source permit'], $preparer->id, $preparer->name);
        $assessments->submit($sourceAssessmentId, $preparer->id, $preparer->name);
        $assessments->verify($sourceAssessmentId, $verifier->id, $verifier->name);
        $assessments->approve($sourceAssessmentId, $approver->id, $approver->name);
        $sourceHash = DB::table('business_permit_assessments')->find($sourceAssessmentId)->approved_hash;
        $paymentId = app(PaymentWorkflow::class)->prepare($sourceAssessmentId, $preparer->id);
        DB::table('business_permit_payment_requests')->where('id', $paymentId)->update([
            'status' => 'provider_confirmed', 'attempt_reference' => 'SIMULATED-RENEWAL-SOURCE',
            'provider_target_minor' => 500, 'provider_collected_minor' => 500,
            'provider_checked_at' => now(), 'provider_confirmed_at' => now(),
        ]);
        $treasury = app(TreasuryWorkflow::class);
        $treasury->recordCollection($paymentId, $preparer->id, $preparer->name);
        $treasury->recordReceipt($paymentId, 'TEST-RENEW-OR', now()->toDateString(), $preparer->id, $preparer->name);
        $release = app(PermitReleaseWorkflow::class);
        $release->authorize($original->id, 'TEST-RENEW-AUTH', true, $preparer->id, $preparer->name);
        $number = 'TEST-RENEW-SOURCE';
        app(PermitIssuanceWorkflow::class)->issue($original->id, [
            'permit_number' => $number, 'issued_on' => now()->toDateString(), 'valid_from' => now()->toDateString(),
            'valid_until' => now()->addYear()->toDateString(), 'municipality' => 'Test Municipality',
            'signatory_name' => 'Test Mayor', 'signatory_title' => 'Mayor', 'heading' => 'Business Permit',
            'statement' => 'Test statement', 'issue_confirmed' => true,
        ], $preparer->id, $preparer->name);

        $release->release($original->id, $number, $original->owner_name, $preparer->id, $preparer->name);
        $issued = DB::table('business_permit_issuances')->where('permit_number', $number)->sole();
        $municipality = 'renewal-rehearsal';
        $definitions = app(WorkflowDefinitionRepository::class);
        $definitionId = $definitions->storeDraft($municipality, file_get_contents(app_path('Domain/BusinessPermits/Definitions/staff-permit.v1.yaml')), $preparer->id);
        $definitions->publish($definitionId, $preparer->id);
        $exit = Artisan::call('permits:publish-development-renewal', ['definition' => $definitionId, 'actor' => $preparer->id]);
        abort_unless($exit === 0, 409);
        $revision = DB::table('permit_rule_revisions')->where('municipality_key', $municipality)->sole()->id;

        return [
            'customer' => $customer->email, 'staff' => $staff->map->only(['id', 'email'])->all(),
            'source' => $original->id, 'sourceAssessmentId' => $sourceAssessmentId, 'sourceHash' => $sourceHash,
            'permit' => $issued->permit_number, 'issuance' => $issued->id, 'pdfHash' => $issued->pdf_hash,
            'revision' => $revision, 'definition' => $definitionId, 'details' => $details,
            'year' => now()->subYear()->year,
        ];
    });
    file_put_contents($output.'/renewal-fixture.json', json_encode($fixture, JSON_THROW_ON_ERROR));
    echo $fixture['revision'];

    return;
}

$fixture = json_decode(file_get_contents($output.'/renewal-fixture.json'), true, flags: JSON_THROW_ON_ERROR);
$result = json_decode(file_get_contents($output.'/renewal-result.json'), true, flags: JSON_THROW_ON_ERROR);
$draft = DB::table('business_permit_applications')->find($result['application']);
$record = DB::table('business_permit_assessments')->find($result['assessment']);
app(AssessmentWorkflow::class)->assertApprovedSnapshot($record);
$signed = DB::table('permit_declarations')->where('application_id', $draft->id)->sole();
$declaration = json_decode($signed->declaration, true, flags: JSON_THROW_ON_ERROR);
$snapshot = json_decode($record->snapshot_data, true, flags: JSON_THROW_ON_ERROR);
$pin = DB::table('permit_application_rule_pins')->where('application_id', $draft->id)->sole();
$run = DB::table('permit_workflow_runs')->where('application_id', $draft->id)->sole();
$lines = array_column($snapshot['lines'], 'amount', 'source_reference');
$expected = [];
foreach ($result['evidence'] as $code => $amount) {
    $expected['Renewal fee / '.$code] = $amount;
}
$png = base64_decode($signed->signature_png, true);
$checks = [
    'renewal links to the released permit' => (int) $draft->renews_issuance_id === (int) $fixture['issuance'],
    'signed declaration preserves the details and classification' => $declaration['details'] === $fixture['details']
        && $declaration['classification'] === 'Fresh Fish Retailer',
    'signed receipts identify the permit, year, and amount' => $declaration['renewal']['permit_number'] === $fixture['permit']
        && $declaration['renewal']['receipts_year'] === $fixture['year']
        && $declaration['renewal']['declared_receipts_minor'] === 130_000_000,
    'assessment binds the saved signature' => $png !== false && str_starts_with($png, "\x89PNG")
        && $signed->fingerprint === hash('sha256', $signed->declaration.hash('sha256', $png))
        && $snapshot['renewal']['declaration_fingerprint'] === $signed->fingerprint,
    'approved total and line amounts match' => $record->submitted_total === '14535.00' && $lines === $expected,
    'three distinct staff performed the decisions' => (int) $record->submitted_by === $fixture['staff']['preparer']['id']
        && (int) $record->verified_by === $fixture['staff']['verifier']['id']
        && (int) $record->approved_by === $fixture['staff']['approver']['id'],
    'scope is pinned to the fixture revision and workflow' => (int) $pin->revision_id === $fixture['revision']
        && (int) $run->definition_id === $fixture['definition'],
    'original assessment and permit remain intact' => DB::table('business_permit_assessments')->find($fixture['sourceAssessmentId'])->approved_hash === $fixture['sourceHash']
        && DB::table('business_permit_issuances')->find($fixture['issuance'])->pdf_hash === $fixture['pdfHash'],
    'no renewal payment exists' => ! DB::table('business_permit_payment_requests')->where('assessment_id', $record->id)->exists(),
    'the live pilot is inactive' => app(PilotActivation::class)->current() === null,
];
foreach ($checks as $name => $passed) {
    if (! $passed) {
        throw new RuntimeException("Renewal verification failed: {$name}.");
    }
}
echo "Verified signed evidence, all seven charges, distinct staff, pinned revision, original permit integrity, and inactive pilot.\n";
