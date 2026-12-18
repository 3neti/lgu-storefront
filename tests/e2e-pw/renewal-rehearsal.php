<?php

use App\Domain\BusinessPermits\AssessmentWorkflow;
use App\Domain\BusinessPermits\BusinessPermitApplication;
use App\Domain\BusinessPermits\PaymentWorkflow;
use App\Domain\BusinessPermits\PermitIssuanceWorkflow;
use App\Domain\BusinessPermits\PermitOrderWorkflow;
use App\Domain\BusinessPermits\PermitPdfTemplates;
use App\Domain\BusinessPermits\PermitReleaseWorkflow;
use App\Domain\BusinessPermits\PermitRenewals;
use App\Domain\BusinessPermits\PilotActivation;
use App\Domain\BusinessPermits\PublicPermitVerification;
use App\Domain\BusinessPermits\TreasuryWorkflow;
use App\Domain\BusinessPermits\WorkflowDefinitionRepository;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Webkul\Customer\Models\Customer;
use Webkul\Product\Models\Product;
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

$cases = json_decode(file_get_contents(__DIR__.'/../Fixtures/renewal-browser-cases.json'), true, flags: JSON_THROW_ON_ERROR);
$broader = getenv('PERMIT_RECORDING_PROFILE') === 'riverglen-broader-renewal'
    ? json_decode(file_get_contents(__DIR__.'/../Fixtures/blank-store-commissioning/riverglen/broader-renewal-register.json'), true, flags: JSON_THROW_ON_ERROR)
    : null;
$imported = $broader || getenv('PERMIT_RECORDING_PROFILE') === 'riverglen-prior-renewal';
$riverglen = $imported || getenv('PERMIT_RECORDING_PROFILE') === 'riverglen-renewal'
    ? json_decode(file_get_contents(__DIR__.'/../Fixtures/blank-store-commissioning/riverglen/manifest.json'), true, flags: JSON_THROW_ON_ERROR)
    : null;
$editor = $riverglen || getenv('PERMIT_RECORDING_PROFILE') === 'renewal-fee-editor';
$correction = getenv('PERMIT_RECORDING_PROFILE') === 'renewal-correction';
$supplemental = getenv('PERMIT_RECORDING_PROFILE') === 'renewal-supplemental-receipt';
$issuedQr = getenv('PERMIT_RECORDING_PROFILE') === 'renewal-issued-qr';
$treasuryDecrease = getenv('PERMIT_RECORDING_PROFILE') === 'renewal-treasury-decrease';
$case = $cases[$riverglen ? 'riverglen-renewal' : ($editor || $correction ? 'paired-renewal' : ($supplemental || $issuedQr || $treasuryDecrease ? 'fresh-fish-renewal' : getenv('PERMIT_RECORDING_PROFILE')))] ?? throw new RuntimeException('Unknown renewal rehearsal case.');

if ($mode === 'setup') {
    $migrations = [
        'database/migrations/2026_12_17_100000_link_business_permit_renewals_to_issued_permits.php',
        'database/migrations/2026_12_18_100000_add_per_activity_renewal_receipts.php',
        'database/migrations/2026_12_18_110000_select_renewal_fee_revision.php',
        'database/migrations/2026_12_18_120000_version_renewal_assessments.php',
        'database/migrations/2026_12_18_130000_create_renewal_treasury_adjustments.php',
        'database/migrations/2026_12_18_140000_link_supplemental_renewal_receipts.php',
        'database/migrations/2026_12_18_150000_create_renewal_treasury_resolutions.php',
        'database/migrations/2026_12_18_160000_track_renewal_payment_correction_checks.php',
        'database/migrations/2026_12_18_170000_create_imported_prior_permits.php',
        'database/migrations/2026_12_18_180000_add_pending_matches_to_prior_permits.php',
    ];
    if (Artisan::call('migrate', ['--path' => $migrations, '--force' => true]) !== 0) {
        throw new RuntimeException(Artisan::output());
    }

    if ($riverglen && (Product::query()->exists() || BusinessPermitApplication::query()->exists()
        || DB::table('permit_rule_revisions')->exists() || DB::table('permit_pdf_template_selection')->exists())) {
        throw new RuntimeException('Riverglen renewal commissioning requires an empty catalogue and no existing permit configuration.');
    }

    $fixture = DB::transaction(function () use ($case, $riverglen, $imported, $broader) {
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
            'business_name' => 'TEST ONLY '.$case['classification'].' Renewal',
            'owner_name' => 'Renewal Rehearsal',
            'business_address' => 'TEST ONLY 12 Market Road',
            'nature_of_business' => $case['nature'],
            'contact_number' => '09000000000',
        ];
        $sku = $case['sku'];
        $municipality = $riverglen['municipalityKey'] ?? 'renewal-rehearsal';
        $definitions = app(WorkflowDefinitionRepository::class);
        $definitionId = $definitions->storeDraft($municipality, file_get_contents(app_path('Domain/BusinessPermits/Definitions/staff-permit.v1.yaml')), $preparer->id);
        $definitions->publish($definitionId, $preparer->id);
        $exit = Artisan::call('permits:publish-development-renewal', ['definition' => $definitionId, 'actor' => $preparer->id]);
        abort_unless($exit === 0, 409);
        $revision = DB::table('permit_rule_revisions')->where('municipality_key', $municipality)->sole()->id;

        $number = 'TEST-RENEW-SOURCE';
        $priorValidUntil = now()->addYear()->toDateString();
        if ($imported) {
            $other = Customer::factory()->create([
                'email' => 'renewal-other@recording.test', 'password' => Hash::make('RecordingOnly2026!'),
                'status' => true, 'is_verified' => true,
            ]);
            DB::table('permit_classifications')->insertOrIgnore(array_map(
                fn ($code, $name) => compact('code', 'name'),
                array_keys($case['activities']),
                array_values($case['activities']),
            ));
            if ($broader) {
                foreach (['single', 'missingSchedule'] as $scenario) {
                    DB::table('permit_classifications')->insertOrIgnore([
                        'code' => $broader[$scenario]['sku'], 'name' => $broader[$scenario]['name'],
                    ]);
                }
            }
            $provenance = ['otherCustomer' => $other->email, 'customerId' => $customer->id, 'priorValidUntil' => $priorValidUntil, 'alreadyMatchedPermit' => 'RG-HANDOFF-MATCHED'];
        } else {
            $original = BusinessPermitApplication::factory()->create($details + [
                'customer_id' => $customer->id, 'status' => 'reviewed', 'fee_sku' => $sku, 'fee_name' => $case['classification'],
            ]);
            if (isset($case['activities'])) {
                $sourceProduct = Product::factory()->virtual()->create();
                $effective = json_encode([
                    'sku' => $sku, 'tasks' => [], 'businesses' => array_keys($case['activities']),
                    'business_labels' => array_values($case['activities']),
                    'fixed_business_lines' => [
                        'Source permit' => ['description' => 'Original fee', 'amount' => '5.00', 'product_sku' => $sourceProduct->sku],
                    ],
                ], JSON_THROW_ON_ERROR);
                DB::table('permit_application_rule_pins')->insert([
                    'application_id' => $original->id, 'revision_id' => $revision,
                    'fingerprint' => DB::table('permit_rule_revisions')->find($revision)->fingerprint,
                    'effective_rules' => $effective, 'effective_hash' => hash('sha256', $effective), 'created_at' => now(),
                ]);
            }

            $assessments = app(AssessmentWorkflow::class);
            $sourceAssessmentId = $assessments->start($original->id, $preparer->id, $preparer->name);
            if (! isset($case['activities'])) {
                $assessments->addLine($sourceAssessmentId, ['description' => 'Original fee', 'amount' => '5.00', 'source_reference' => 'Source permit'], $preparer->id, $preparer->name);
            }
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
            $provenance = [
                'source' => $original->id, 'sourceAssessmentId' => $sourceAssessmentId, 'sourceHash' => $sourceHash,
                'issuance' => $issued->id, 'pdfHash' => $issued->pdf_hash,
            ];
        }
        foreach (array_keys($case['lines']) as $code) {
            $sku = 'DEV-RENEWAL-'.strtoupper(str_contains($code, ' / ') ? substr($code, strrpos($code, ' / ') + 3) : $code);
            if (! Product::query()->where('sku', $sku)->where('type', 'virtual')->exists()) {
                Product::factory()->virtual()->create(['sku' => $sku]);
            }
        }

        return [
            'today' => now()->toDateString(),
            'validFrom' => Carbon::parse($priorValidUntil)->addDay()->toDateString(),
            'validUntil' => Carbon::parse($priorValidUntil)->addDay()->addYearNoOverflow()->subDay()->toDateString(),
            'customer' => $customer->email, 'staff' => $staff->map->only(['id', 'email'])->all(),
            'permit' => $number,
            'revision' => $revision, 'definition' => $definitionId, 'details' => $details,
            'year' => now()->subYear()->year,
        ] + $provenance;
    });
    file_put_contents($output.'/renewal-fixture.json', json_encode($fixture, JSON_THROW_ON_ERROR));
    echo $fixture['revision'];

    return;
}

$fixture = json_decode(file_get_contents($output.'/renewal-fixture.json'), true, flags: JSON_THROW_ON_ERROR);
$result = json_decode(file_get_contents($output.'/renewal-result.json'), true, flags: JSON_THROW_ON_ERROR);
if ($correction) {
    $old = DB::table('business_permit_assessments')->find($result['assessment']);
    $new = DB::table('business_permit_assessments')->find($result['revisedAssessment']);
    $oldPayment = DB::table('business_permit_payment_requests')->find($result['oldPayment']);
    $newPayment = DB::table('business_permit_payment_requests')->find($result['payment']);
    $orders = app(PermitOrderWorkflow::class);
    $oldOrder = $orders->existing($old->id, $old->approved_hash);
    $newOrder = $orders->existing($new->id, $new->approved_hash);
    $invoice = $newOrder->invoices()->sole();
    $declarations = DB::table('permit_declarations')->where('application_id', $result['application'])->orderBy('id')->get();
    $prior = json_decode($declarations[0]->declaration, true, flags: JSON_THROW_ON_ERROR);
    $revised = json_decode($declarations[1]->declaration, true, flags: JSON_THROW_ON_ERROR);
    $snapshot = json_decode($new->snapshot_data, true, flags: JSON_THROW_ON_ERROR);
    $oldSnapshot = json_decode($old->snapshot_data, true, flags: JSON_THROW_ON_ERROR);
    $expected = [];
    foreach ($case['lines'] as $code => $amount) {
        $expected['Renewal fee / '.$code] = $code === 'MAYOR-EGG-DEALER / business-tax' ? '6294.75' : $amount;
    }
    app(AssessmentWorkflow::class)->assertApprovedSnapshot($new);
    if ($declarations->count() !== 2 || $revised['previous_declaration_id'] !== $declarations[0]->id
        || $prior['renewal']['activity_receipts_minor'] !== $case['grossByActivity']
        || $revised['renewal']['activity_receipts_minor'] !== array_replace($case['grossByActivity'], ['MAYOR-EGG-DEALER' => 200000000])
        || $snapshot['renewal']['declaration_fingerprint'] !== $declarations[1]->fingerprint
        || $oldSnapshot['renewal']['declaration_fingerprint'] !== $declarations[0]->fingerprint
        || $snapshot['renewal']['revision_id'] !== $fixture['revision'] || $oldSnapshot['renewal']['revision_id'] !== $fixture['revision']
        || app(PermitRenewals::class)->selectedRevisionId() !== $result['replacementRevision'] || $fixture['revision'] === $result['replacementRevision']
        || $old->status !== 'superseded' || $old->submitted_total !== '21118.50' || $new->submitted_total !== '20829.75'
        || ! hash_equals($old->approved_hash, hash('sha256', $old->snapshot_data))
        || array_column($snapshot['lines'], 'amount', 'source_reference') !== $expected
        || $oldPayment->status !== 'superseded' || $oldPayment->pay_code || $oldOrder->status !== 'canceled' || $oldOrder->invoices()->exists()
        || $newPayment->status !== 'provider_confirmed' || (int) $newPayment->provider_collected_minor !== 2082975
        || $invoice->state !== 'paid' || (int) round($invoice->grand_total * 100) !== 2082975
        || $invoice->items->count() !== count($expected) || app(PilotActivation::class)->current()) {
        throw new RuntimeException('The renewal correction did not preserve the signed history and reconcile the revised assessment.');
    }
    foreach ($snapshot['lines'] as $line) {
        $item = $newOrder->items->sole(fn ($item) => (string) $item->additional['permit_assessment_line_id'] === $line['id']);
        $invoiceItem = $invoice->items->sole('order_item_id', $item->id);
        if ((float) $invoiceItem->total !== (float) $line['amount']) {
            throw new RuntimeException('The corrected invoice line does not match '.$line['source_reference'].'.');
        }
    }
    echo "Verified both signatures, pinned fees, canceled checkout, and the corrected ₱20,829.75 invoice.\n";

    return;
}

if ($issuedQr) {
    $outcome = getenv('PERMIT_RECORDING_RENEWAL_OUTCOME');
    $applicationPayments = DB::table('business_permit_payment_requests as payment')
        ->join('business_permit_assessments as assessment', 'assessment.id', '=', 'payment.assessment_id')
        ->where('assessment.application_id', $result['application'])->get(['payment.*']);
    $original = $applicationPayments->sole('id', $result['oldPayment'] ?? $result['payment']);
    $previousOrder = app(PermitOrderWorkflow::class)->existing($original->assessment_id, $original->assessment_hash);
    $events = DB::table('business_permit_payment_events')->where('payment_id', $original->id)->pluck('action')->countBy();
    $checks = [
        'one Treasury check opened' => $original->renewal_correction_started_at !== null
            && $events->get('renewal_correction_check_started') === 1,
        'old QR is hidden' => $original->qr_image === null,
        'renewal payment count matches the outcome' => $applicationPayments->count() === ($outcome === 'final_unpaid' ? 2 : 1),
    ];
    if ($outcome === 'pending') {
        $checks += [
            'pending was checked twice' => $original->status === 'awaiting_payment'
                && $events->get('provider_pending') === 2 && (int) $original->provider_collected_minor === 0,
            'no invoice, collection or replacement was created' => ! $previousOrder->invoices()->exists()
                && ! DB::table('business_permit_collections')->where('payment_id', $original->id)->exists()
                && DB::table('business_permit_applications')->find($result['application'])->status === 'reviewed',
        ];
    } elseif ($outcome === 'final_unpaid') {
        $replacement = $applicationPayments->sole('id', $result['payment']);
        $revised = DB::table('business_permit_assessments')->find($result['revisedAssessment']);
        $revision = DB::table('permit_application_rule_pins')->where('application_id', $result['application'])->sole();
        $invoice = app(PermitOrderWorkflow::class)->existing($revised->id, $revised->approved_hash)->invoices()->sole();
        app(AssessmentWorkflow::class)->assertApprovedSnapshot($revised);
        $checks += [
            'one definitive unpaid result and no old invoice or collection' => $original->status === 'superseded'
                && $events->get('provider_closed_unpaid') === 1 && (int) $original->provider_collected_minor === 0
                && $previousOrder->status === 'canceled' && ! $previousOrder->invoices()->exists()
                && ! DB::table('business_permit_collections')->where('payment_id', $original->id)->exists(),
            'one replacement after re-signing under the pinned rules' => (int) $revision->revision_id === $fixture['revision']
                && (int) $revised->revision === 2 && DB::table('permit_declarations')->where('application_id', $result['application'])->count() === 2
                && (int) $replacement->assessment_id === (int) $revised->id && $replacement->status === 'provider_confirmed'
                && $replacement->assessment_hash === $revised->approved_hash && (int) $replacement->provider_collected_minor === 1_516_500
                && $invoice->state === 'paid' && (int) round($invoice->grand_total * 100) === 1_516_500,
        ];
    } else {
        $checks['the original payment was confirmed exactly once'] = $original->status === 'provider_confirmed'
            && $events->get('provider_confirmed') === 1 && $previousOrder->invoices()->count() === 1;
    }
    foreach ($checks as $name => $passed) {
        if (! $passed) {
            throw new RuntimeException("Issued QR rehearsal failed: {$name}.");
        }
    }
    echo "Verified issued QR outcome {$outcome}, safe retries, and replacement checkout policy.\n";
    if ($outcome !== 'confirmed') {
        return;
    }
}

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
foreach ($case['lines'] as $code => $amount) {
    $expected['Renewal fee / '.$code] = $amount;
}
$png = base64_decode($signed->signature_png, true);
$payment = DB::table('business_permit_payment_requests')->where('assessment_id', $record->id)->sole();
$order = app(PermitOrderWorkflow::class)->existing($record->id, $record->approved_hash);
$invoice = $order->invoices()->sole();
$collection = DB::table('business_permit_collections')->where('payment_id', $payment->id)->sole();
$receipt = DB::table('business_permit_receipts')->where('collection_id', $collection->id)->whereNull('renewal_adjustment_id')->sole();
$authorization = DB::table('business_permit_authorizations')->where('application_id', $draft->id)->sole();
$issuance = DB::table('business_permit_issuances')->where('authorization_id', $authorization->id)->sole();
$publicFacts = app(PublicPermitVerification::class)->find($issuance->verification_reference);
foreach ($snapshot['lines'] as $line) {
    $orderItem = $order->items->sole(fn ($item) => (string) $item->additional['permit_assessment_line_id'] === $line['id']);
    $invoiceItem = $invoice->items->sole('order_item_id', $orderItem->id);
    if ($orderItem->name !== $line['description'] || $invoiceItem->name !== $line['description']
        || (float) $orderItem->total !== (float) $line['amount'] || (float) $invoiceItem->total !== (float) $line['amount']
        || (int) $orderItem->qty_ordered !== 1 || (int) $invoiceItem->qty !== 1) {
        throw new RuntimeException('The Bagisto order or invoice differs from '.$line['source_reference'].'.');
    }
}
$checks = [
    'renewal links to its prior permit' => $imported
        ? $draft->renews_issuance_id === null && (int) $draft->renews_prior_import_id === $result['priorImport']
        : (int) $draft->renews_issuance_id === (int) $fixture['issuance'],
    'signed declaration preserves the details and classification' => $declaration['details'] === $fixture['details']
        && $declaration['classification'] === $case['classification'],
    'signed receipts identify the permit, year, and amount' => $declaration['renewal']['permit_number'] === $fixture['permit']
        && $declaration['renewal']['receipts_year'] === $fixture['year']
        && (isset($case['activities'])
            ? $declaration['renewal']['activity_receipts_minor'] === $case['grossByActivity']
                && $declaration['renewal']['activities'] === $case['activities']
            : $declaration['renewal']['declared_receipts_minor'] === $case['grossMinor']),
    'assessment binds the saved signature' => $png !== false && str_starts_with($png, "\x89PNG")
        && $signed->fingerprint === hash('sha256', $signed->declaration.hash('sha256', $png))
        && $snapshot['renewal']['declaration_fingerprint'] === $signed->fingerprint,
    'approved total and line amounts match' => $snapshot['renewal']['calculation']['total_minor'] === $case['totalMinor'] && $lines === $expected,
    'the frozen calculation used the expected band and tax' => isset($case['activities'])
        ? array_map(fn (array $activity) => $activity['tax']['amount_minor'], $snapshot['renewal']['calculation']['activities']) === $case['taxByActivity']
            && array_column($snapshot['renewal']['calculation']['activities'], 'adopted_receipts_minor') === array_values($case['grossByActivity'])
            && array_keys($snapshot['renewal']['calculation']['premises_fees']) === ['solid-waste']
        : (! isset($case['band']) || $snapshot['renewal']['calculation']['tax']['band'] === $case['band'])
            && $snapshot['renewal']['calculation']['adopted_receipts_minor'] === $case['grossMinor']
            && $snapshot['renewal']['calculation']['tax']['amount_minor'] === (int) str_replace('.', '', $case['lines']['business-tax']),
    'three distinct staff performed the decisions' => (int) $record->submitted_by === $fixture['staff']['preparer']['id']
        && (int) $record->verified_by === $fixture['staff']['verifier']['id']
        && (int) $record->approved_by === $fixture['staff']['approver']['id'],
    'scope is pinned to the fixture revision and workflow' => (int) $pin->revision_id === ($result['firstRevision'] ?? $fixture['revision'])
        && (int) $run->definition_id === $fixture['definition'],
    'prior permit evidence remains intact' => $imported
        ? (int) DB::table('permit_prior_imports')->where('id', $result['priorImport'])->value('customer_id') === $fixture['customerId']
            && (int) DB::table('permit_prior_imports')->where('id', $result['priorImport'])->value('imported_by') === $fixture['staff']['preparer']['id']
            && (int) DB::table('permit_prior_imports')->where('id', $result['priorImport'])->value('matched_by') === $fixture['staff']['verifier']['id']
            && DB::table('permit_prior_imports')->where('id', $result['priorImport'])->value('matched_at') !== null
            && DB::table('permit_prior_imports')->where('permit_number', $fixture['permit'])->count() === 1
            && (int) DB::table('permit_prior_imports')->where('permit_number', $fixture['alreadyMatchedPermit'])->value('matched_by') === $fixture['staff']['preparer']['id']
            && DB::table('permit_prior_imports')->count() === ($broader ? 4 : 2)
            && $declaration['renewal']['prior_import_id'] === $result['priorImport']
            && DB::table('business_permit_applications')->where('renews_prior_import_id', $result['priorImport'])->count() === 1
            && ! DB::table('business_permit_issuances')->where('permit_number', $fixture['permit'])->exists()
        : DB::table('business_permit_assessments')->find($fixture['sourceAssessmentId'])->approved_hash === $fixture['sourceHash']
        && DB::table('business_permit_issuances')->find($fixture['issuance'])->pdf_hash === $fixture['pdfHash'],
    'simulated QR matches the approved amount' => $payment->attempt_reference === 'SIM-RENEWAL-'.$payment->id
        && $payment->assessment_hash === $record->approved_hash && $payment->status === 'provider_confirmed'
        && (int) $payment->amount_minor === $case['totalMinor'] && (int) $payment->provider_target_minor === $case['totalMinor']
        && (int) $payment->provider_collected_minor === $case['totalMinor'],
    'native order and paid invoice each contain every approved line' => $order->items->count() === count($expected) && $invoice->items->count() === count($expected)
        && $invoice->state === 'paid' && (int) round($order->grand_total * 100) === $case['totalMinor']
        && (int) round($invoice->grand_total * 100) === $case['totalMinor'],
    'Treasury receipt matches the collection' => $receipt->receipt_number === $result['receipt']
        && (int) $receipt->amount_minor === $case['totalMinor'] && $collection->receipt_completed_at !== null,
    'the permit was issued and released against the receipt' => (int) $authorization->receipt_id === (int) $receipt->id
        && $authorization->released_at !== null && $run->completed_at !== null,
    'released public facts match the printed permit' => $publicFacts
        && $publicFacts['permit_number'] === $result['permit'] && $publicFacts['prior_permit_number'] === $fixture['permit']
        && $publicFacts['issued_on'] === $fixture['today']
        && $publicFacts['valid_from'] === $result['validFrom'] && $publicFacts['valid_until'] === $result['validUntil']
        && (! isset($case['activities']) || $publicFacts['classification'] === implode(', ', $case['activities']))
        && $publicFacts['date_status'] === 'not_yet_started'
        && $result['qr'] === route('permits.verify', ['reference' => $issuance->verification_reference]),
    'the live pilot is inactive' => app(PilotActivation::class)->current() === null,
];
if ($supplemental) {
    $adjustment = DB::table('permit_renewal_treasury_adjustments')->where('payment_id', $payment->id)->sole();
    $extra = DB::table('business_permit_receipts')->where('renewal_adjustment_id', $adjustment->id)->sole();
    $checks['one supplemental receipt reconciles and clears the release hold'] = $adjustment->status === 'reconciled'
        && (int) $adjustment->original_minor === 1_453_500 && (int) $adjustment->confirmed_minor === 63_000
        && (int) $adjustment->revised_minor === 1_516_500 && (int) $extra->amount_minor === 63_000
        && $extra->receipt_number === $result['supplementalReceipt']
        && (int) $receipt->amount_minor + (int) $extra->amount_minor === 1_516_500;
}
if ($treasuryDecrease) {
    $adjustment = DB::table('permit_renewal_treasury_adjustments')->where('payment_id', $payment->id)->sole();
    $resolution = DB::table('permit_renewal_treasury_resolutions')->where('adjustment_id', $adjustment->id)->sole();
    $checks['one exact overpayment decision reconciles without replacing the original invoice or receipt'] =
        $adjustment->status === 'reconciled' && (int) $adjustment->original_minor === 1_453_500
        && (int) $adjustment->revised_minor === 1_390_500 && (int) $adjustment->delta_minor === -63_000
        && (int) $resolution->amount_minor === 63_000 && $resolution->disposition === getenv('PERMIT_RECORDING_TREASURY_DECISION')
        && $resolution->reference === $result['resolution']['reference']
        && (int) $receipt->amount_minor === 1_453_500
        && DB::table('business_permit_receipts')->where('collection_id', $collection->id)->count() === 1
        && DB::table('business_permit_assessments')->where('application_id', $draft->id)->count() === 1;
}
foreach ($checks as $name => $passed) {
    if (! $passed) {
        throw new RuntimeException("Renewal verification failed: {$name}.");
    }
}
if ($riverglen) {
    $template = json_decode($issuance->template_snapshot, true, flags: JSON_THROW_ON_ERROR);
    $selected = app(PermitPdfTemplates::class)->active();
    if (! $selected || $template['admin_version_id'] !== $selected->id
        || $template['background_hash'] !== hash_file('sha256', base_path($riverglen['permitArtwork']))
        || $issuance->pdf_hash !== hash_file('sha256', $output.'/Renewed business permit.pdf')
        || $publicFacts['municipality'] !== $riverglen['municipalityName']) {
        throw new RuntimeException('The released permit did not use the selected Riverglen artwork and municipality.');
    }
}

if ($editor) {
    $replacement = DB::table('business_permit_assessments')->find($result['replacementAssessment']);
    app(AssessmentWorkflow::class)->assertApprovedSnapshot($replacement);
    $replacementPin = DB::table('permit_application_rule_pins')->where('application_id', $replacement->application_id)->sole();
    $replacementLines = array_column(json_decode($replacement->snapshot_data, true, flags: JSON_THROW_ON_ERROR)['lines'], 'amount', 'source_reference');
    $replacementShared = number_format(($case['replacementSharedMinor'] ?? 275000) / 100, 2, '.', '');
    $replacementTotal = ($case['replacementTotalMinor'] ?? 2136850) / 100;
    $replacementExpected = array_replace($expected, ['Renewal fee / premises / solid-waste' => $replacementShared]);
    $replacementRules = json_decode(DB::table('permit_rule_revisions')->find($result['replacementRevision'])->rules, true, flags: JSON_THROW_ON_ERROR);
    if ($replacementRules['skus']['MAYOR-FRESH-FISH-RETAILER']['other_fees']['solid-waste']['amount_minor'] !== ($case['sharedMinor'] ?? 250000)
        || $result['firstRevision'] === $result['replacementRevision']
        || (int) $replacementPin->revision_id !== $result['replacementRevision']
        || app(PermitRenewals::class)->selectedRevisionId() !== ($result['coverageRevision'] ?? $result['replacementRevision'])
        || (int) round($record->submitted_total * 100) !== $case['totalMinor']
        || (int) round($replacement->submitted_total * 100) !== ($case['replacementTotalMinor'] ?? 2136850)
        || $replacementLines !== $replacementExpected) {
        throw new RuntimeException('The assessed revisions did not preserve the original amount and apply the new shared fee.');
    }
    echo 'Admin publication verified. Original renewal remains ₱'.number_format($case['totalMinor'] / 100, 2)
        .'; new renewal uses ₱'.number_format($replacementTotal, 2).".\n";
}

if ($broader) {
    $single = $broader['single'];
    $singleAssessment = DB::table('business_permit_assessments')->find($result['single']['assessment']);
    app(AssessmentWorkflow::class)->assertApprovedSnapshot($singleAssessment);
    $singleApplication = BusinessPermitApplication::findOrFail($singleAssessment->application_id);
    $singlePrior = DB::table('permit_prior_imports')->find($singleApplication->renews_prior_import_id);
    $singlePin = DB::table('permit_application_rule_pins')->where('application_id', $singleApplication->id)->sole();
    $singleRules = DB::table('permit_rule_revisions')->find($singlePin->revision_id);
    $singleSnapshot = json_decode($singleAssessment->snapshot_data, true, flags: JSON_THROW_ON_ERROR);
    $singlePayment = DB::table('business_permit_payment_requests')->where('assessment_id', $singleAssessment->id)->sole();
    $singleOrder = app(PermitOrderWorkflow::class)->existing($singleAssessment->id, $singleAssessment->approved_hash);
    $singleInvoice = $singleOrder->invoices()->sole();
    $singleLines = array_column($singleSnapshot['lines'], 'amount', 'source_reference');
    $singleExpected = [];
    foreach ($single['lines'] as $code => $value) {
        $singleExpected['Renewal fee / '.$code] = $value;
    }
    foreach ($singleSnapshot['lines'] as $line) {
        $orderItem = $singleOrder->items->sole(fn ($item) => (string) $item->additional['permit_assessment_line_id'] === $line['id']);
        $invoiceItem = $singleInvoice->items->sole('order_item_id', $orderItem->id);
        if ((float) $orderItem->total !== (float) $line['amount'] || (float) $invoiceItem->total !== (float) $line['amount']) {
            throw new RuntimeException('The single-activity order or invoice differs from '.$line['source_reference'].'.');
        }
    }
    $missingSchedule = DB::table('permit_prior_imports')->where('permit_number', $broader['missingSchedule']['permit'])->sole();
    $missingGroup = DB::table('permit_prior_imports')->where('permit_number', $broader['missingGroup']['permit'])->sole();
    $coverageRevision = DB::table('permit_rule_revisions')->whereNotNull('published_at')->find($result['coverageRevision']);
    $fixed = json_decode($coverageRevision->rules, true, flags: JSON_THROW_ON_ERROR);
    $previous = json_decode($singleRules->rules, true, flags: JSON_THROW_ON_ERROR);
    $gapSkus = $broader['missingGroup']['skus'];
    sort($gapSkus);
    $gapGroup = implode('+', $gapSkus);
    if ($coverageRevision->id <= $singleRules->id
        || ! isset($fixed['skus'][$broader['missingSchedule']['sku']], $fixed['activity_groups'][$gapGroup])
        || isset($previous['skus'][$broader['missingSchedule']['sku']]) || isset($previous['activity_groups'][$gapGroup])) {
        throw new RuntimeException('The final publication did not resolve both gaps in a new revision.');
    }
    if ($singlePrior->permit_number !== $fixture['alreadyMatchedPermit']
        || $singleApplication->fee_sku !== $single['sku']
        || (int) $singlePin->revision_id !== $result['replacementRevision'] || $singlePin->fingerprint !== $singleRules->fingerprint
        || $singleSnapshot['renewal']['calculation']['adopted_receipts_minor'] !== $single['receiptsMinor']
        || $singleSnapshot['renewal']['calculation']['tax']['schedule'] !== $single['scheduleCode']
        || json_decode($singleRules->rules, true, flags: JSON_THROW_ON_ERROR)['skus'][$single['sku']]['schedule']['code'] !== $single['scheduleCode']
        || $singleLines !== $singleExpected
        || $singlePayment->assessment_hash !== $singleAssessment->approved_hash || $singlePayment->status !== 'provider_confirmed'
        || $singlePayment->attempt_reference !== 'SIM-RENEWAL-'.$singlePayment->id
        || (int) $singlePayment->amount_minor !== $single['totalMinor']
        || (int) $singlePayment->provider_collected_minor !== $single['totalMinor']
        || (int) $singlePayment->provider_target_minor !== $single['totalMinor']
        || $singleInvoice->state !== 'paid'
        || (int) round($singleOrder->grand_total * 100) !== $single['totalMinor']
        || (int) round($singleInvoice->grand_total * 100) !== $single['totalMinor']
        || $singleInvoice->items->count() !== count($singleExpected)
        || $missingSchedule->customer_id !== null
        || DB::table('business_permit_applications')->whereIn('renews_prior_import_id', [$missingSchedule->id, $missingGroup->id])->exists()) {
        throw new RuntimeException('The broader register did not preserve eligibility, the pinned single-activity schedule, and its exact checkout.');
    }
    echo "Broader register verified: four permits across four classifications, two coverage gaps, and exact single-activity checkout.\n";
}

echo "Verified signed evidence, all approved charges, distinct staff, pinned revision, receipt, release, public verification, and inactive pilot.\n";
