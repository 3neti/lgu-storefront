<?php

use App\Domain\BusinessPermits\AssessmentWorkflow;
use App\Domain\BusinessPermits\BuildingPermits;
use App\Domain\BusinessPermits\BusinessPermitApplication;
use App\Domain\BusinessPermits\ConfigurableWorkflowDefinition;
use App\Domain\BusinessPermits\DemolitionPermits;
use App\Domain\BusinessPermits\ExcavationPermits;
use App\Domain\BusinessPermits\PermitOrderWorkflow;
use App\Domain\BusinessPermits\PermitPdfTemplates;
use App\Domain\BusinessPermits\PermitQuestionRevisions;
use App\Domain\BusinessPermits\PermitRenewals;
use App\Domain\BusinessPermits\PermitRulePin;
use App\Domain\BusinessPermits\PilotActivation;
use App\Domain\BusinessPermits\StaffWorkflowExecution;
use App\Domain\BusinessPermits\WorkflowDefinitionRepository;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Symfony\Component\Yaml\Yaml;
use Webkul\Customer\Models\Customer;
use Webkul\Product\Models\Product;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
$directory = getenv('PERMIT_RECORDING_DIR');
$database = DB::connection()->getDatabaseName();
if (! $app->environment('testing') || $database !== getenv('LGU_RECORDING_DB')
    || ! preg_match('/\Algu_recording_[a-f0-9]{12}\z/', $database) || ! $directory || ! is_dir($directory)
    || app(PilotActivation::class)->current()) {
    throw new RuntimeException('The Building Permit rehearsal requires a disposable store with the live pilot inactive.');
}

$riverglen = getenv('PERMIT_RECORDING_PROFILE') === 'riverglen-building';
$excavationCorrection = getenv('PERMIT_RECORDING_PROFILE') === 'excavation-corrections';
$excavationApprovedCorrection = getenv('PERMIT_RECORDING_PROFILE') === 'excavation-approved-corrections';
$excavationIssued = getenv('PERMIT_RECORDING_PROFILE') === 'excavation-issued-qr';
$excavationTreasury = getenv('PERMIT_RECORDING_PROFILE') === 'excavation-treasury';
$excavation = $excavationTreasury || $excavationIssued || $excavationApprovedCorrection || $excavationCorrection || getenv('PERMIT_RECORDING_PROFILE') === 'excavation-permit';
$demolitionCorrection = getenv('PERMIT_RECORDING_PROFILE') === 'demolition-corrections';
$demolitionApprovedCorrection = getenv('PERMIT_RECORDING_PROFILE') === 'demolition-approved-corrections';
$demolitionIssued = getenv('PERMIT_RECORDING_PROFILE') === 'demolition-issued-qr';
$demolitionTreasury = getenv('PERMIT_RECORDING_PROFILE') === 'demolition-treasury';
$demolition = $demolitionTreasury || $demolitionIssued || $demolitionApprovedCorrection || $demolitionCorrection || getenv('PERMIT_RECORDING_PROFILE') === 'demolition-permit';
$service = $demolition ? app(DemolitionPermits::class) : ($excavation ? app(ExcavationPermits::class) : app(BuildingPermits::class));
$guardedWorkflow = $demolitionTreasury || $demolitionIssued || $demolitionApprovedCorrection || $demolitionCorrection || getenv('PERMIT_RECORDING_GUARDED_WORKFLOW') === '1';
$fourServices = getenv('PERMIT_RECORDING_FOUR_SERVICES') === '1' && getenv('PERMIT_RECORDING_PROFILE') === 'demolition-permit';
$fulfillAll = $fourServices && getenv('PERMIT_RECORDING_FULFILL_ALL') === '1';
$renewBusiness = $fulfillAll && getenv('PERMIT_RECORDING_RENEW_BUSINESS') === '1';
$treasuryExceptions = $renewBusiness && getenv('PERMIT_RECORDING_TREASURY_HANDOFF') === '1' && getenv('PERMIT_RECORDING_TREASURY_EXCEPTIONS') === '1';
$restrictedTreasury = $treasuryExceptions && getenv('PERMIT_RECORDING_TREASURY_ROLES') === '1';
$commissionRoles = $restrictedTreasury && getenv('PERMIT_RECORDING_COMMISSION_ROLES') === '1';
$fixturePath = $directory.'/Building rehearsal fixture.json';
if (($argv[1] ?? '') === 'setup') {
    if (Product::query()->exists() || DB::table('business_permit_applications')->exists() || app(BuildingPermits::class)->selected() || app(ExcavationPermits::class)->selected() || app(DemolitionPermits::class)->selected()) {
        throw new RuntimeException('The Building Permit browser rehearsal must start with an empty catalogue and no applications or selected rules.');
    }
    $fixture = DB::transaction(function () use ($riverglen, $excavation, $demolition, $guardedWorkflow, $fourServices, $fulfillAll, $renewBusiness, $treasuryExceptions, $restrictedTreasury, $commissionRoles) {
        $staff = DB::table('admins')->pluck('id', 'email');
        $municipality = ($riverglen || $excavation || $demolition) ? 'riverglen-development' : 'building-browser';
        $office = DB::table('permit_offices')->insertGetId(['municipality_key' => $municipality, 'code' => 'engineering', 'name' => 'Engineering']);
        DB::table('permit_office_memberships')->insert(['office_id' => $office, 'admin_id' => $staff['approver@recording.test']]);
        $definitions = app(WorkflowDefinitionRepository::class);
        $id = $definitions->storeDraft($municipality, file_get_contents(app_path('Domain/BusinessPermits/Definitions/office-permit.v'.($guardedWorkflow ? 2 : 1).'.yaml')), $staff['preparer@recording.test']);
        $definitions->publish($id, $staff['preparer@recording.test']);
        Product::factory()->virtual()->create(['sku' => BuildingPermits::SKU]);
        foreach (['building@recording.test', 'other-building@recording.test'] as $email) {
            Customer::factory()->create(['email' => $email, 'password' => Hash::make('RecordingOnly2026!'), 'status' => true, 'is_verified' => true]);
        }

        $fixture = ['definition' => $id, 'guardedWorkflow' => $guardedWorkflow, 'engineering' => $staff['approver@recording.test'], 'today' => now()->toDateString()];
        if ($excavation || $demolition) {
            Product::factory()->virtual()->create(['sku' => ExcavationPermits::SKU]);
            $actor = $staff['preparer@recording.test'];
            $artwork = file_get_contents(base_path('tests/Fixtures/blank-store-commissioning/riverglen/permit-artwork.pdf'));
            $template = app(PermitPdfTemplates::class)->store('Riverglen Building baseline', $artwork, $actor);
            DB::table('permit_pdf_templates')->where('id', $template)->update(['published_at' => now(), 'published_by' => $actor]);
            $building = app(BuildingPermits::class);
            $revision = $building->commission($id, 42500, $actor, ['site_plan', 'construction_scope'], $template);
            $applicant = Customer::where('email', 'building@recording.test')->sole();
            $application = $building->submit($applicant->id, 'Test applicant', [
                'business_name' => 'Building Permit baseline', 'owner_name' => 'Test applicant',
                'business_address' => 'Riverglen Civic Annex', 'nature_of_business' => 'One-storey extension',
                'contact_number' => '09000000000',
            ], [
                'site_plan' => Pdf::loadHTML('<h1>Baseline building plan</h1>')->output(),
                'construction_scope' => Pdf::loadHTML('<h1>Baseline construction scope</h1>')->output(),
            ]);
            $pin = DB::table('permit_application_rule_pins')->where('application_id', $application->id)->sole();
            $fixture += ['buildingApplication' => $application->id, 'buildingRevision' => $revision,
                'buildingTemplate' => $template, 'buildingPin' => $pin->effective_hash, 'buildingRevisionHash' => $pin->fingerprint];
        }

        if ($demolition) {
            Product::factory()->virtual()->create(['sku' => DemolitionPermits::SKU]);
            $excavationService = app(ExcavationPermits::class);
            $excavationArtwork = Pdf::loadHTML('<h1>RIVERGLEN EXCAVATION BASELINE</h1>')->setPaper('a4')->output();
            $template = app(PermitPdfTemplates::class)->store('Riverglen Excavation baseline', $excavationArtwork, $actor);
            DB::table('permit_pdf_templates')->where('id', $template)->update(['published_at' => now(), 'published_by' => $actor]);
            $revision = $excavationService->commission($id, 65000, $actor, templateId: $template);
            $application = $excavationService->submit($applicant->id, 'Test applicant', [
                'business_name' => 'Excavation Permit baseline', 'owner_name' => 'Test applicant',
                'business_address' => 'Riverglen Civic Annex', 'nature_of_business' => 'Drainage trench',
                'contact_number' => '09000000000',
            ], [
                'excavation_plan' => Pdf::loadHTML('<h1>Baseline excavation plan</h1>')->output(),
                'site_restoration_plan' => Pdf::loadHTML('<h1>Baseline restoration plan</h1>')->output(),
            ]);
            $pin = DB::table('permit_application_rule_pins')->where('application_id', $application->id)->sole();
            $fixture += ['excavationApplication' => $application->id, 'excavationRevision' => $revision,
                'excavationTemplate' => $template, 'excavationPin' => $pin->effective_hash, 'excavationRevisionHash' => $pin->fingerprint];
        }

        if ($fulfillAll) {
            $staffDefinition = $definitions->storeDraft($municipality, file_get_contents(app_path('Domain/BusinessPermits/Definitions/staff-permit.v3.yaml')), $staff['preparer@recording.test']);
            $definitions->publish($staffDefinition, $staff['preparer@recording.test']);
            $fixture['staffDefinition'] = $staffDefinition;
        }
        if ($restrictedTreasury) {
            $templates = Yaml::parseFile(app_path('Domain/BusinessPermits/Definitions/commissioning-starters.v1.yaml'))['roles'];
            $staffRoles = [
                'assessment' => ['assessment', 'routing'],
                'assessment-verifier' => ['verification'],
                'assessment-approver' => ['approval', 'assessment'],
                'engineering' => ['office'],
                'treasury' => ['treasury'],
                'release' => ['issuance'],
            ];
            foreach ($staffRoles as $key => $roleTemplates) {
                $permissions = [];
                foreach ($roleTemplates as $roleTemplate) {
                    $permissions = array_merge($permissions, $templates[$roleTemplate]['permissions']);
                }
                if (in_array($key, ['assessment-verifier', 'assessment-approver'], true)) {
                    $permissions[] = 'permit-assessments';
                }
                $label = 'Handoff '.ucwords(str_replace('-', ' ', $key));
                $role = $commissionRoles ? 1 : DB::table('roles')->insertGetId([
                    'name' => $label, 'permission_type' => 'custom',
                    'permissions' => json_encode(array_values(array_unique($permissions)), JSON_THROW_ON_ERROR),
                ]);
                if ($commissionRoles) {
                    $fixture['commissionedRoles'][$key] = [
                        'label' => $label, 'template' => $roleTemplates[0], 'name' => $municipality.' · '.$templates[$roleTemplates[0]]['name'],
                        'permissions' => array_values(array_unique($permissions)), 'edit' => $permissions !== $templates[$roleTemplates[0]]['permissions'],
                    ];
                }
                $account = DB::table('admins')->insertGetId([
                    'name' => $label, 'email' => $key.'-handoff@recording.test',
                    'password' => Hash::make('RecordingOnly2026!'), 'role_id' => $role, 'status' => true,
                ]);
                $fixture['handoffStaff'][$key] = $account;
                if ($key === 'engineering' && ! $commissionRoles) {
                    DB::table('permit_office_memberships')->insert(['office_id' => $office, 'admin_id' => $account]);
                }
            }
        }
        if ($treasuryExceptions) {
            Product::factory()->virtual()->create(['sku' => 'DEV-RENEWAL-PROCESSING']);
        }
        if ($renewBusiness) {
            Product::factory()->virtual()->create(['sku' => 'DEV-RENEWAL-BUSINESS-TAX']);
        }
        if ($fourServices) {
            Product::factory()->virtual()->create(['sku' => 'MAYOR-MANUFACTURER-1']);
        }

        return $fixture;
    });
    $fixture += $riverglen ? [
        'amountMinor' => 42500, 'replacementMinor' => 57500,
        'templateName' => 'Riverglen Building Permit · Development',
        'templateMarker' => 'RIVERGLEN MUNICIPAL SERVICES',
        'artwork' => base_path('tests/Fixtures/blank-store-commissioning/riverglen/permit-artwork.pdf'),
    ] : ['amountMinor' => 30030, 'replacementMinor' => 35030];
    if ($excavation) {
        $artwork = $directory.'/Riverglen excavation artwork.pdf';
        file_put_contents($artwork, Pdf::loadHTML('<style>@page{margin:12mm}h1{color:#79532c;font-size:17pt}hr{color:#79532c}</style><h1>RIVERGLEN EXCAVATION SERVICES</h1><hr>')->setPaper('a4')->output());
        $fixture = [
            'amountMinor' => 65000, 'replacementMinor' => 72500,
            'templateName' => 'Riverglen Excavation Permit · Development',
            'templateMarker' => 'RIVERGLEN EXCAVATION SERVICES',
            'artwork' => $artwork,
        ] + $fixture;
    }
    if ($demolition) {
        $artwork = $directory.'/Riverglen demolition artwork.pdf';
        file_put_contents($artwork, Pdf::loadHTML('<style>@page{margin:12mm}h1{color:#496041;font-size:17pt}hr{color:#496041}</style><h1>RIVERGLEN DEMOLITION SERVICES</h1><hr>')->setPaper('a4')->output());
        $fixture = [
            'amountMinor' => 85000, 'replacementMinor' => 92500,
            'templateName' => 'Riverglen Demolition Permit · Development', 'templateMarker' => 'RIVERGLEN DEMOLITION SERVICES',
            'storefrontLabel' => 'Demolition Permit · Riverglen', 'artwork' => $artwork,
        ] + $fixture;
    }
    foreach ($service::DOCUMENTS as $kind => $label) {
        file_put_contents($directory.'/'.$kind.'.pdf', Pdf::loadHTML('<h1>Development specimen: '.$label.'</h1>')->output());
    }
    if (in_array(getenv('PERMIT_RECORDING_PROFILE'), ['building-corrections', 'building-approved-corrections', 'building-issued-qr'], true)
        || ($guardedWorkflow && getenv('PERMIT_RECORDING_PROFILE') === 'building-treasury')) {
        file_put_contents($directory.'/site_plan_revised.pdf', Pdf::loadHTML('<h1>Development specimen: revised site plan with lot dimensions</h1>')->output());
    }
    if ($excavationCorrection || $excavationApprovedCorrection || $excavationIssued || ($guardedWorkflow && $excavationTreasury)) {
        file_put_contents($directory.'/site_restoration_plan_revised.pdf', Pdf::loadHTML('<h1>Development specimen: restoration plan with pavement reinstatement details</h1>')->output());
    }
    if ($demolitionCorrection || $demolitionApprovedCorrection || $demolitionIssued || $demolitionTreasury) {
        file_put_contents($directory.'/debris_management_plan_revised.pdf',
            Pdf::loadHTML('<h1>Development specimen: debris management plan with sorting and hauling details</h1>')->output());
    }
    file_put_contents($fixturePath, json_encode($fixture, JSON_THROW_ON_ERROR));

    return;
}
if (($argv[1] ?? '') !== 'verify') {
    throw new RuntimeException('Choose setup or verify.');
}

$fixture = json_decode(file_get_contents($fixturePath), true, flags: JSON_THROW_ON_ERROR);
$result = json_decode(file_get_contents($directory.'/Building rehearsal result.json'), true, flags: JSON_THROW_ON_ERROR);
$application = $result['application'];
$issuedOutcome = $result['issuedOutcome'] ?? null;
$paymentEventCount = fn (int $payment, string $action): int => DB::table('business_permit_payment_events')
    ->where('payment_id', $payment)->where('action', $action)->count();
$pin = app(PermitRulePin::class)->find($application);
$run = DB::table('permit_workflow_runs')->where('application_id', $application)->sole();
$assessment = DB::table('business_permit_assessments')->where('application_id', $application)->where('status', 'approved')->sole();
app(AssessmentWorkflow::class)->assertApprovedSnapshot($assessment);
$snapshot = json_decode($assessment->snapshot_data, true, flags: JSON_THROW_ON_ERROR);
$payment = DB::table('business_permit_payment_requests')->where('assessment_id', $assessment->id)->sole();
if ($guardedWorkflow) {
    $definition = DB::table('permit_workflow_definitions')->find($fixture['definition']);
    $guardedOutcomes = [
        'document_requested', 'document_replaced', 'payment_reconciliation_started', 'payment_closed_unpaid',
        'superseded_for_document_correction', 'treasury_correction_opened', 'treasury_correction_reconciled',
    ];
    $tasks = DB::table('permit_workflow_tasks')->where('application_id', $application)
        ->whereIn('outcome', $guardedOutcomes)->orderBy('sequence')->get(['step', 'outcome', 'evidence_id']);
    $expect = match (true) {
        $issuedOutcome === 'final_unpaid' => ['payment_reconciliation_started', 'payment_closed_unpaid', 'superseded_for_document_correction', 'document_replaced'],
        $issuedOutcome !== null => ['payment_reconciliation_started'],
        isset($result['treasury']) => ['document_requested', 'document_replaced', 'treasury_correction_opened', 'treasury_correction_reconciled'],
        isset($result['oldAssessment']) => ['superseded_for_document_correction', 'document_replaced'],
        isset($result['correction']) => ['document_requested', 'document_replaced'],
        default => [],
    };
    $yaml = app(ConfigurableWorkflowDefinition::class)->validatePinned($definition->definition, $definition->definition_hash);
    if ((int) $definition->version !== 2 || (int) $run->definition_id !== (int) $definition->id
        || $run->definition_hash !== $definition->definition_hash || (int) $pin['definition_id'] !== (int) $definition->id
        || $tasks->pluck('outcome')->all() !== $expect) {
        throw new RuntimeException('The application did not execute the expected guarded transitions under its pinned workflow.');
    }
    foreach ($tasks as $task) {
        $evidence = match ($task->outcome) {
            'payment_reconciliation_started', 'payment_closed_unpaid' => $result['issuedPayment'],
            'treasury_correction_opened', 'treasury_correction_reconciled' => DB::table('permit_renewal_treasury_adjustments')->where('application_id', $application)->sole()->id,
            default => $result['correction'],
        };
        if (! isset($yaml['steps'][$task->step]['guarded_transitions'][$task->outcome]) || (int) $task->evidence_id !== (int) $evidence) {
            throw new RuntimeException('A guarded workflow task did not match its YAML source or evidence.');
        }
    }
    file_put_contents($directory.'/Guarded workflow audit.json', json_encode([
        'definition' => $definition->id, 'version' => $definition->version, 'hash' => $run->definition_hash, 'guarded_tasks' => $tasks,
    ], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT).PHP_EOL);
    echo "Verified the version 2 YAML pin and exact guarded transition evidence.\n";
}

if ($issuedOutcome === 'pending') {
    $order = app(PermitOrderWorkflow::class)->existing($assessment->id, $assessment->approved_hash);
    if ((int) $payment->id !== $result['issuedPayment'] || (int) $pin['revision_id'] !== $result['pinnedRevision']
        || $payment->status !== 'awaiting_payment' || ! $payment->renewal_correction_started_at
        || $payment->qr_image !== null || ! $payment->attempt_reference || ! $payment->provider_checked_at
        || (int) $payment->provider_target_minor !== $fixture['amountMinor'] || (int) $payment->provider_collected_minor !== 0
        || $payment->provider_confirmed_at || $order->invoices()->exists()
        || $paymentEventCount($payment->id, 'renewal_correction_check_started') !== 1
        || $paymentEventCount($payment->id, 'provider_pending') !== 2
        || DB::table('business_permit_assessments')->where('application_id', $application)->count() !== 1
        || DB::table('business_permit_collections')->where('payment_id', $payment->id)->exists()
        || DB::table('permit_building_document_corrections')->where('application_id', $application)->exists()
        || app(StaffWorkflowExecution::class)->currentAction($application) !== 'collect_payment') {
        throw new RuntimeException('Pending Building Permit reconciliation did not retain the original hold and checkout.');
    }
    echo "Verified pending project permit QR, one hold, two provider checks, and no correction or replacement checkout.\n";

    return;
}
$amount = number_format($fixture['amountMinor'] / 100, 2, '.', '');
$collection = DB::table('business_permit_collections')->where('payment_id', $payment->id)->sole();
$receipt = DB::table('business_permit_receipts')->where('collection_id', $collection->id)->whereNull('renewal_adjustment_id')->sole();
$authorization = DB::table('business_permit_authorizations')->where('application_id', $application)->sole();
$issuance = DB::table('business_permit_issuances')->where('authorization_id', $authorization->id)->sole();
$work = DB::table('permit_office_work as work')->join('permit_office_routings as routing', 'routing.id', '=', 'work.routing_id')
    ->where('routing.application_id', $application)->select('work.*')->sole();
$order = app(PermitOrderWorkflow::class)->existing($assessment->id, $assessment->approved_hash);
$invoice = $order->invoices()->sole();
$line = $snapshot['lines'][0];
$orderItem = $order->items->sole();
$invoiceItem = $invoice->items->sole();
if ((int) $pin['revision_id'] !== $result['pinnedRevision']
    || (int) $service->selected()->id !== $result['replacementRevision']
    || $result['pinnedRevision'] === $result['replacementRevision']
    || (int) $run->definition_id !== $fixture['definition'] || ! $run->completed_at
    || (int) $work->ordered_by !== $fixture['engineering'] || (int) $work->certified_by !== $fixture['engineering']
    || $snapshot['building']['revision_id'] != $pin['revision_id']
    || count($snapshot['lines']) !== 1 || $line['description'] !== $service::NAME.' fee'
    || $line['amount'] !== $amount || $assessment->submitted_total !== $amount
    || $payment->status !== 'provider_confirmed' || $payment->attempt_reference !== 'SIM-'.strtoupper($service->serviceKey()).'-'.$payment->id
    || ! hash_equals($assessment->approved_hash, $payment->assessment_hash)
    || (int) $payment->amount_minor !== $fixture['amountMinor'] || (int) $payment->provider_collected_minor !== $fixture['amountMinor']
    || $orderItem->sku !== $service::SKU || (string) $orderItem->additional['permit_assessment_line_id'] !== $line['id']
    || (int) $invoiceItem->order_item_id !== (int) $orderItem->id || $invoice->state !== 'paid'
    || (int) round($order->grand_total * 100) !== $fixture['amountMinor'] || (int) round($invoice->grand_total * 100) !== $fixture['amountMinor']
    || (int) round($invoiceItem->total * 100) !== $fixture['amountMinor']
    || (int) $receipt->amount_minor !== $fixture['amountMinor'] || ! $authorization->released_at
    || hash_file('sha256', $directory.'/'.$service::NAME.'.pdf') !== $issuance->pdf_hash) {
    throw new RuntimeException('The browser checkout, approved fees, office work, or released documents did not match the pinned Building Permit.');
}
if (! $excavation && ! $demolition && (in_array(getenv('PERMIT_RECORDING_PROFILE'), ['building-corrections', 'building-approved-corrections'], true) || $issuedOutcome === 'final_unpaid')) {
    $correction = DB::table('permit_building_document_corrections')->where('application_id', $application)->sole();
    $original = hash_file('sha256', $directory.'/site_plan.pdf');
    $replacement = hash_file('sha256', $directory.'/site_plan_revised.pdf');
    $authority = hash_file('sha256', $directory.'/proof_of_site_authority.pdf');
    if ($correction->id != $result['correction'] || $correction->kind !== 'site_plan'
        || (int) $correction->requested_by !== $fixture['engineering']
        || (int) $correction->work_id !== (int) $work->id
        || $correction->previous_hash !== $original || $correction->replacement_hash !== $replacement
        || ! $correction->resubmitted_at || ($correction->reviewed_at ?? $work->ordered_at) < $correction->resubmitted_at
        || $pin['building']['document_hashes']['site_plan'] !== $original
        || $snapshot['building']['reviewed_document_hashes'] !== ['site_plan' => $replacement, 'proof_of_site_authority' => $authority]
        || hash('sha256', app(BuildingPermits::class)->document($application, 'site_plan', 'original')) !== $original) {
        throw new RuntimeException('Building correction evidence did not preserve the original and record the document Engineering reviewed.');
    }
    echo "Verified the requested site plan replacement, authorized actor, retained original, and revised assessment document fingerprint.\n";
}
if (getenv('PERMIT_RECORDING_PROFILE') === 'building-approved-corrections' || $excavationApprovedCorrection || $demolitionApprovedCorrection || $issuedOutcome === 'final_unpaid') {
    $correction = DB::table('permit_building_document_corrections')->where('application_id', $application)->sole();
    $old = DB::table('business_permit_assessments')->find($result['oldAssessment']);
    $oldPayment = DB::table('business_permit_payment_requests')->find($result['oldPayment']);
    $oldOrder = app(PermitOrderWorkflow::class)->existing($old->id, $old->approved_hash);
    $oldSnapshot = json_decode($old->snapshot_data, true, flags: JSON_THROW_ON_ERROR);
    if ($old->status !== 'superseded' || $old->submitted_total !== $amount
        || ! hash_equals($old->approved_hash, hash('sha256', $old->snapshot_data))
        || isset($oldSnapshot['building']['reviewed_document_hashes'])
        || (int) $oldSnapshot['building']['revision_id'] !== $result['pinnedRevision']
        || $assessment->revision !== 2 || $oldPayment->status !== 'superseded'
        || ($issuedOutcome !== 'final_unpaid' && ($oldPayment->pay_code !== null || $oldPayment->attempt_reference !== null))
        || ($issuedOutcome === 'final_unpaid' && ((int) $oldPayment->id !== $result['issuedPayment']
            || (int) $payment->id === (int) $oldPayment->id || ! $oldPayment->pay_code || ! $oldPayment->attempt_reference
            || $oldPayment->provider_confirmed_at || (int) $oldPayment->provider_target_minor !== $fixture['amountMinor']
            || (int) $oldPayment->provider_collected_minor !== 0 || ! $oldPayment->provider_checked_at
            || $paymentEventCount($oldPayment->id, 'renewal_correction_check_started') !== 1
            || $paymentEventCount($oldPayment->id, 'provider_closed_unpaid') !== 1))
        || $oldOrder->status !== 'canceled' || $oldOrder->invoices()->exists()
        || (int) $correction->superseded_assessment_id !== (int) $old->id
        || (int) $correction->reviewed_by !== $fixture['engineering']
        || $correction->review_reference !== match (true) {
            $demolition => 'TEST-ENG-REREVIEW: Revised debris management plan accepted',
            $excavation => 'TEST-ENG-REREVIEW: Revised restoration plan accepted',
            default => 'TEST-ENG-REREVIEW: Revised site plan accepted',
        }
        || DB::table('permit_workflow_tasks')->where('application_id', $application)
            ->where('outcome', 'superseded_for_document_correction')->value('evidence_id') != $correction->id) {
        throw new RuntimeException('The approved correction did not preserve the original assessment, close the old checkout, and record Engineering re-review.');
    }
    echo "Verified the canceled uninvoiced checkout, immutable superseded assessment, and re-reviewed replacement with one matching invoice.\n";
}
if ($issuedOutcome === 'confirmed') {
    if ((int) $payment->id !== $result['issuedPayment']
        || $paymentEventCount($payment->id, 'renewal_correction_check_started') !== 1
        || $paymentEventCount($payment->id, 'provider_confirmed') !== 1
        || DB::table('business_permit_assessments')->where('application_id', $application)->count() !== 1
        || DB::table('permit_building_document_corrections')->where('application_id', $application)->exists()) {
        throw new RuntimeException('Confirmed Building Permit reconciliation must retain one payment and invoice without reopening review.');
    }
    echo "Verified confirmed project permit QR reconciled once, retained one invoice, and proceeded through Treasury and release.\n";
}

if ($excavation) {
    $building = app(BuildingPermits::class)->selected();
    $buildingPin = DB::table('permit_application_rule_pins')->where('application_id', $fixture['buildingApplication'])->sole();
    $baseline = app(PermitRulePin::class)->find($fixture['buildingApplication']);
    $template = json_decode($issuance->template_snapshot, true, flags: JSON_THROW_ON_ERROR);
    if ($building->id != $fixture['buildingRevision'] || $buildingPin->revision_id != $fixture['buildingRevision']
        || $buildingPin->effective_hash !== $fixture['buildingPin'] || $buildingPin->fingerprint !== $fixture['buildingRevisionHash']
        || $building->fingerprint !== $fixture['buildingRevisionHash'] || $baseline['fees']['engineering']['minor'] !== 42500
        || $baseline['building']['template']['id'] != $fixture['buildingTemplate']
        || array_keys($baseline['building']['document_hashes']) !== ['site_plan', 'construction_scope']
        || array_keys($pin['building']['document_hashes']) !== ExcavationPermits::DEFAULT_DOCUMENTS
        || $pin['building']['document_hashes']['site_restoration_plan'] !== hash_file('sha256', $directory.'/site_restoration_plan.pdf')
        || $snapshot['building']['document_hashes'] !== $pin['building']['document_hashes']
        || $template['heading'] !== ExcavationPermits::NAME || $template['admin_version_id'] != $result['templateId']
        || $template['background_hash'] !== hash_file('sha256', $fixture['artwork'])
        || $pin['building']['template']['id'] != $result['templateId']
        || $fixture['buildingTemplate'] == $result['templateId']) {
        throw new RuntimeException('Excavation Permit issuance or Building Permit revision isolation failed.');
    }
    echo "Verified distinct Excavation Permit checklist and artwork and the unchanged Building Permit selection, fee, template and pin.\n";
}

if ($fourServices) {
    $business = $result['business'];
    $businessPin = app(PermitRulePin::class)->find($business['application']);
    $newDemolition = app(PermitRulePin::class)->find($result['newApplication']);
    $question = DB::table('business_permit_applications')->where('id', $business['application'])->value('question_revision_id');
    $selectedQuestion = app(PermitQuestionRevisions::class)->selected();
    if ((int) $businessPin['revision_id'] !== $business['revision'] || (int) $question !== (int) $selectedQuestion->id
        || $businessPin['businesses'] !== ['MAYOR-MANUFACTURER-1']
        || array_column($businessPin['fixed_business_lines'], 'amount') !== ['425.00']
        || (int) $newDemolition['revision_id'] !== $result['replacementRevision']
        || $newDemolition['fees']['engineering']['minor'] !== 92500
        || (int) $pin['revision_id'] !== $result['pinnedRevision'] || $pin['fees']['engineering']['minor'] !== 85000) {
        throw new RuntimeException('The four-service rehearsal changed a pinned application or failed to apply the replacement fee to the new application.');
    }
    echo "Verified the signed New Business fee pin and the original and replacement Demolition application fees.\n";
}

if ($fulfillAll) {
    $expected = [
        $fixture['buildingApplication'] => 42500,
        $fixture['excavationApplication'] => 65000,
        $result['business']['application'] => 42500,
        $application => 85000,
    ];
    if ($renewBusiness) {
        $renewal = $result['renewal'];
        $source = BusinessPermitApplication::findOrFail($result['business']['application']);
        $draft = BusinessPermitApplication::findOrFail($renewal['application']);
        $renewals = app(PermitRenewals::class);
        $renewalPin = app(PermitRulePin::class)->find($draft->id);
        $priorIssuance = $renewals->releasedIssuance($source->id);
        if ((int) $draft->renews_issuance_id !== (int) $priorIssuance->id
            || $draft->customer_id !== $source->customer_id || $draft->classification_selection !== $source->classification_selection
            || $draft->only(['business_name', 'owner_name', 'business_address', 'nature_of_business', 'contact_number'])
                !== $source->only(['business_name', 'owner_name', 'business_address', 'nature_of_business', 'contact_number'])
            || (int) $renewalPin['revision_id'] !== $renewal['revision']
            || (int) $renewals->selectedRevisionId() !== $renewal['replacement']
            || $renewalPin['renewal']['declared_receipts_minor'] !== 10000000
            || array_column($renewalPin['renewal_lines'], 'amount') !== ($treasuryExceptions ? ['500.00', '25.00'] : ['525.00'])) {
            throw new RuntimeException('The shared-store renewal did not preserve its prior permit, signed receipts or pinned fee.');
        }
        $expected[$draft->id] = 52500;
    }
    $handoff = $result['handoff'] ?? null;
    if ($handoff) {
        if ($handoff['application'] !== $result['newApplication'] || count($handoff['unchanged']) !== 5) {
            throw new RuntimeException('The Treasury handoff did not preserve five existing records and resume the replacement Demolition application.');
        }
        $expected[$handoff['application']] = 92500;
    }
    $proof = [];
    $exceptionProof = [];
    foreach ($expected as $applicationId => $minor) {
        $approved = DB::table('business_permit_assessments')->where('application_id', $applicationId)->where('status', 'approved')->sole();
        app(AssessmentWorkflow::class)->assertApprovedSnapshot($approved);
        $paid = DB::table('business_permit_payment_requests')->where('assessment_id', $approved->id)->sole();
        $collected = DB::table('business_permit_collections')->where('payment_id', $paid->id)->sole();
        $receiptQuery = DB::table('business_permit_receipts')->where('collection_id', $collected->id);
        $split = $treasuryExceptions && $applicationId === $result['renewal']['application'];
        $receipted = (clone $receiptQuery)->where('receipt_group', 'general')->sole();
        $receiptCount = $receiptQuery->count();
        if ($split) {
            $lastReceipt = (clone $receiptQuery)->where('receipt_group', 'processing')->sole();
            $verifierId = DB::table('admins')->where('email', 'verifier@recording.test')->value('id');
            $preparerId = DB::table('admins')->where('email', 'preparer@recording.test')->value('id');
            if ((int) $receipted->recorded_by !== (int) $preparerId || (int) $lastReceipt->recorded_by !== (int) $verifierId
                || (int) $receipted->amount_minor !== 50000 || (int) $lastReceipt->amount_minor !== 2500
                || ! $collected->receipt_completed_at) {
                throw new RuntimeException('The final receipt group was not resolved by the second operator for the exact amount.');
            }
            $exceptionProof['receipt_groups'] = [
                'application' => $applicationId,
                'first_receipt' => $receipted->receipt_number,
                'last_receipt' => $lastReceipt->receipt_number,
                'resolved_by' => $lastReceipt->recorded_by_name,
                'released_at' => $issued->released_at,
            ];
            echo "Verified distinct operators completed the two approved receipt groups.\n";
        }
        $issued = DB::table('business_permit_authorizations')->where('application_id', $applicationId)->sole();
        $nativeOrder = app(PermitOrderWorkflow::class)->existing($approved->id, $approved->approved_hash);
        $nativeInvoice = $nativeOrder->invoices()->sole();
        if ((int) round($approved->submitted_total * 100) !== $minor || (int) $paid->amount_minor !== $minor
            || (int) $paid->provider_collected_minor !== $minor || (int) $collected->amount_minor !== $minor
            || (int) $receiptQuery->sum('amount_minor') !== $minor || $receiptCount !== ($split ? 2 : 1) || ! $issued->released_at
            || (int) round($nativeOrder->grand_total * 100) !== $minor
            || (int) round($nativeInvoice->grand_total * 100) !== $minor || $nativeInvoice->state !== 'paid') {
            throw new RuntimeException('The four-service fulfillment amounts or release did not reconcile.');
        }
        if ($handoff && $applicationId === $handoff['application']) {
            $actor = DB::table('admins')->where('email', $handoff['receiver'])->sole();
            $confirmation = DB::table('business_permit_payment_events')->where('payment_id', $paid->id)
                ->where('action', 'provider_confirmed')->sole();
            if ((int) $paid->id !== $handoff['payment'] || $paid->status !== 'provider_confirmed'
                || ! $paid->attempt_reference || (int) $approved->prepared_by === (int) $actor->id
                || (int) $confirmation->actor_id !== (int) $actor->id || $confirmation->actor_type !== 'admin'
                || (int) $collected->recorded_by !== (int) $actor->id || (int) $receipted->recorded_by !== (int) $actor->id
                || $receipted->receipt_number !== $handoff['receipt'] || $issued->permit_number !== $handoff['permit']) {
                throw new RuntimeException('The second operator did not reconcile and receipt the same issued QR exactly once.');
            }
            if ($treasuryExceptions) {
                $events = DB::table('business_permit_payment_events')->where('payment_id', $paid->id);
                $mismatch = (clone $events)->where('action', 'review_required')->sole();
                $recovery = (clone $events)->where('action', 'invoice_recovered')->sole();
                $preparerId = $restrictedTreasury ? $fixture['handoffStaff']['assessment']
                    : DB::table('admins')->where('email', 'preparer@recording.test')->value('id');
                if ((int) $mismatch->actor_id !== (int) $preparerId || (int) $recovery->actor_id !== (int) $actor->id
                    || $recovery->actor_type !== 'admin' || $mismatch->id >= $confirmation->id || $confirmation->id >= $recovery->id) {
                    throw new RuntimeException('The exception resolution did not preserve the original hold and recovery actors.');
                }
                $exceptionProof['payment_mismatch'] = [
                    'application' => $applicationId, 'payment' => (int) $paid->id,
                    'hold_event' => $mismatch->id, 'confirmation_event' => $confirmation->id,
                    'resolved_by' => $actor->name, 'confirmed_minor' => (int) $paid->provider_collected_minor,
                ];
                $exceptionProof['missing_invoice'] = [
                    'application' => $applicationId, 'recovery_event' => $recovery->id,
                    'invoice' => (int) $nativeInvoice->id, 'resolved_by' => $actor->name,
                    'released_at' => $issued->released_at,
                ];
                echo "Verified the mismatch and invoice recovery audit, then exact reconciliation through release.\n";
            }
            if ($restrictedTreasury) {
                $staff = $fixture['handoffStaff'];
                $issuance = DB::table('business_permit_issuances')->where('authorization_id', $issued->id)->sole();
                $officeWork = DB::table('permit_office_work as work')
                    ->join('permit_office_routings as routing', 'routing.id', '=', 'work.routing_id')
                    ->where('routing.application_id', $applicationId)->sole(['work.ordered_by', 'work.certified_by']);
                if ((int) $approved->prepared_by !== $staff['assessment']
                    || (int) $approved->verified_by !== $staff['assessment-verifier']
                    || (int) $approved->approved_by !== $staff['assessment-approver']
                    || (int) $officeWork->ordered_by !== $staff['engineering']
                    || (int) $officeWork->certified_by !== $staff['engineering']
                    || (int) $actor->id !== $staff['treasury']
                    || (int) $issued->authorized_by !== $staff['release'] || (int) $issuance->issued_by !== $staff['release']
                    || (int) $issued->released_by !== $staff['release']) {
                    throw new RuntimeException('The role-scoped handoff did not retain separate assessment, Engineering, Treasury and release actors.');
                }
                $roles = DB::table('admins')->join('roles', 'roles.id', '=', 'admins.role_id')
                    ->whereIn('admins.id', array_values($staff))->get(['admins.id', 'admins.name', 'roles.permission_type', 'roles.permissions']);
                if ($roles->count() !== count($staff) || $roles->contains(fn ($role) => $role->permission_type !== 'custom')) {
                    throw new RuntimeException('A handoff operation relied on an unrestricted account.');
                }
                if ($commissionRoles) {
                    $imported = DB::table('permit_starter_roles')->where('municipality_key', 'riverglen-development')->pluck('role_id', 'template_code');
                    $assigned = DB::table('admins')->whereIn('id', array_values($staff))->pluck('role_id', 'id');
                    foreach ($fixture['commissionedRoles'] as $key => $commissioned) {
                        $roleId = $imported->get($commissioned['template']);
                        $permissions = DB::table('roles')->where('id', $roleId)->value('permissions');
                        if (! $roleId || (int) $assigned[$staff[$key]] !== (int) $roleId
                            || array_diff($commissioned['permissions'], json_decode($permissions, true, flags: JSON_THROW_ON_ERROR))
                            || array_diff(json_decode($permissions, true, flags: JSON_THROW_ON_ERROR), $commissioned['permissions'])) {
                            throw new RuntimeException('The staff account did not receive the expected imported role: '.$key);
                        }
                    }
                    $membership = DB::table('permit_office_memberships as memberships')->join('permit_offices as offices', 'offices.id', '=', 'memberships.office_id')
                        ->where('memberships.admin_id', $staff['engineering'])->where('memberships.active', true)
                        ->where('offices.municipality_key', 'riverglen-development')->sole(['offices.code', 'memberships.admin_id']);
                    if ($imported->count() !== 7 || $membership->code !== 'engineering') {
                        throw new RuntimeException('Starter import or Engineering membership did not persist.');
                    }
                    file_put_contents($directory.'/Role commissioning audit.json', json_encode([
                        'imported_roles' => $imported, 'staff_roles' => $assigned, 'engineering_membership' => $membership,
                    ], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT).PHP_EOL);
                    echo "Verified the seven imported starter roles, six Admin assignments, and Engineering membership.\n";
                }
                file_put_contents($directory.'/Treasury role handoff audit.json', json_encode([
                    'application' => $applicationId, 'roles' => $roles, 'assessment_preparer' => $approved->prepared_by,
                    'assessment_verifier' => $approved->verified_by, 'assessment_approver' => $approved->approved_by,
                    'engineering_certifier' => $officeWork->certified_by, 'payment_recovery_operator' => $confirmation->actor_id,
                    'receipt_operator' => $receipted->recorded_by, 'release_operator' => $issued->released_by,
                ], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT).PHP_EOL);
                echo "Verified custom-role actors for Engineering, all three assessment decisions, Treasury, and permit release.\n";
            }
            file_put_contents($directory.'/Treasury handoff audit.json', json_encode([
                'application' => $applicationId, 'payment' => (int) $paid->id, 'provider_confirmation' => $confirmation->id,
                'treasury_operator' => $actor->name, 'amount_minor' => $minor, 'invoice' => (int) $nativeInvoice->id,
                'collection' => (int) $collected->id, 'receipt' => $receipted->receipt_number,
                'permit' => $issued->permit_number, 'preserved_applications' => array_keys($handoff['unchanged']),
            ], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT).PHP_EOL);
            echo "Verified second-operator reconciliation, collection and receipt with duplicate-free retries.\n";
        }
        $proof[] = [
            'application' => $applicationId, 'amount_minor' => $minor, 'invoice' => (int) $nativeInvoice->id,
            'receipt' => $receipted->receipt_number, 'permit' => $issued->permit_number,
        ];
    }
    if ($treasuryExceptions) {
        if (count($exceptionProof) !== 3) {
            throw new RuntimeException('The exception audit is missing one of its three resolutions.');
        }
        file_put_contents($directory.'/Treasury exception audit.json', json_encode($exceptionProof, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT).PHP_EOL);
    }
    file_put_contents($directory.'/Four-service fulfillment audit.json', json_encode($proof, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT).PHP_EOL);
    echo 'Verified reconciled assessments, payments, native invoices, receipts and releases for '.count($proof)." applications.\n";
}

if ($demolition) {
    $baselinePins = [];
    foreach (['building' => app(BuildingPermits::class), 'excavation' => app(ExcavationPermits::class)] as $key => $baselineService) {
        $selection = $baselineService->selected();
        $applicationId = $fixture[$key.'Application'];
        $prior = app(PermitRulePin::class)->find($applicationId);
        $saved = DB::table('permit_application_rule_pins')->where('application_id', $applicationId)->sole();
        if ((int) $selection->id !== $fixture[$key.'Revision'] || (int) $prior['revision_id'] !== $fixture[$key.'Revision']
            || $saved->effective_hash !== $fixture[$key.'Pin'] || $saved->fingerprint !== $fixture[$key.'RevisionHash']
            || $selection->fingerprint !== $fixture[$key.'RevisionHash'] || $prior['building']['template']['id'] != $fixture[$key.'Template']
            || $prior['fees']['engineering']['minor'] !== ($key === 'building' ? 42500 : 65000)) {
            throw new RuntimeException('Publishing Demolition Permit changed an existing project permit selection or pin.');
        }
        $baselinePins[$key] = [
            'application' => $applicationId, 'selected_revision' => (int) $selection->id,
            'pinned_revision' => (int) $prior['revision_id'], 'revision_hash' => $saved->fingerprint,
            'pin_hash' => $saved->effective_hash, 'template_id' => $prior['building']['template']['id'],
            'fee_minor' => $prior['fees']['engineering']['minor'],
        ];
    }
    $template = json_decode($issuance->template_snapshot, true, flags: JSON_THROW_ON_ERROR);
    if (array_keys($pin['building']['document_hashes']) !== DemolitionPermits::DEFAULT_DOCUMENTS
        || $pin['building']['document_hashes']['debris_management_plan'] !== hash_file('sha256', $directory.'/debris_management_plan.pdf')
        || $snapshot['building']['document_hashes'] !== $pin['building']['document_hashes']
        || $template['heading'] !== DemolitionPermits::NAME || $template['admin_version_id'] != $result['templateId']
        || $template['background_hash'] !== hash_file('sha256', $fixture['artwork'])
        || $service->storefrontLabel() !== $fixture['storefrontLabel'] || ! $service->storefrontVisible()) {
        throw new RuntimeException('The Demolition checkout did not preserve its commissioned checklist or template.');
    }
    $operators = DB::table('admins')->get(['id', 'name', 'email'])->keyBy('email');
    $drafter = $operators['preparer@recording.test'];
    $publisher = $operators['verifier@recording.test'];
    $publishedTemplate = DB::table('permit_pdf_templates')->whereNotNull('published_at')->find($result['templateId']);
    $publishedRevision = DB::table('permit_rule_revisions')->find($result['pinnedRevision']);
    $savedPin = DB::table('permit_application_rule_pins')->where('application_id', $application)->sole();
    if (! $publishedTemplate || (int) $publishedTemplate->created_by !== (int) $drafter->id
        || (int) $publishedTemplate->published_by !== (int) $publisher->id
        || (int) $publishedRevision->published_by !== (int) $publisher->id
        || $publishedRevision->fingerprint !== $savedPin->fingerprint) {
        throw new RuntimeException('The second operator did not publish the Demolition template and the revision pinned by the application.');
    }
    file_put_contents($directory.'/Demolition handoff audit.json', json_encode([
        'draft_created_by' => $drafter->name,
        'template_published_by' => $publisher->name,
        'first_demolition_configuration_published_by' => $publisher->name,
        'building' => $baselinePins['building'],
        'excavation' => $baselinePins['excavation'],
        'demolition' => [
            'application' => $application, 'pinned_revision' => (int) $pin['revision_id'],
            'selected_revision' => (int) $service->selected()->id, 'revision_hash' => $savedPin->fingerprint,
            'pin_hash' => $savedPin->effective_hash, 'template_id' => (int) $publishedTemplate->id,
            'fee_minor' => $fixture['amountMinor'], 'permit_number' => $result['permitNumber'],
        ],
        'live_pilot_active' => false,
    ], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT).PHP_EOL);
    echo "Verified second-operator Demolition template and revision publication.\n";
    echo "Verified reusable Demolition commissioning, storefront visibility, pinned ₱850.00 checkout, and preserved Building and Excavation selections and pins.\n";
}

if (getenv('PERMIT_RECORDING_PROFILE') === 'excavation-permit') {
    $admin = DB::table('admins')->get(['id', 'name', 'email'])->keyBy('email');
    $preparer = $admin['preparer@recording.test'];
    $publisher = $admin['verifier@recording.test'];
    $template = DB::table('permit_pdf_templates')->whereNotNull('published_at')->find($result['templateId']);
    $published = DB::table('permit_rule_revisions')->find($result['pinnedRevision']);
    $newPin = app(PermitRulePin::class)->find($result['newApplication']);
    $building = app(BuildingPermits::class)->selected();
    $snapshotPin = DB::table('permit_application_rule_pins')->where('application_id', $application)->sole();
    if (! $template || (int) $template->created_by !== (int) $preparer->id
        || (int) $template->published_by !== (int) $publisher->id || (int) $published->published_by !== (int) $publisher->id
        || $published->municipality_key !== 'riverglen-development' || $published->fingerprint !== $snapshotPin->fingerprint
        || $newPin['sku'] !== ExcavationPermits::SKU || (int) $newPin['revision_id'] !== $result['replacementRevision']
        || $newPin['fees']['engineering']['minor'] !== 72500
        || array_keys($newPin['building']['document_hashes']) !== ExcavationPermits::DEFAULT_DOCUMENTS
        || isset($newPin['building']['template'])) {
        throw new RuntimeException('The second-operator handoff or the new excavation application did not match the selected revision.');
    }
    file_put_contents($directory.'/Excavation handoff audit.json', json_encode([
        'draft_created_by' => $preparer->name,
        'template_published_by' => $publisher->name,
        'first_excavation_configuration_published_by' => $publisher->name,
        'building' => [
            'application' => $fixture['buildingApplication'], 'selected_revision' => (int) $building->id,
            'pinned_revision' => $fixture['buildingRevision'], 'fee_minor' => 42500,
            'template_id' => $fixture['buildingTemplate'], 'revision_hash' => $fixture['buildingRevisionHash'],
            'pin_hash' => $fixture['buildingPin'],
        ],
        'excavation' => [
            'application' => $application, 'pinned_revision' => (int) $pin['revision_id'], 'fee_minor' => $fixture['amountMinor'],
            'template_id' => $result['templateId'], 'revision_hash' => $published->fingerprint,
            'pin_hash' => $snapshotPin->effective_hash, 'selected_revision' => $result['replacementRevision'],
            'new_application' => $result['newApplication'], 'new_application_fee_minor' => $newPin['fees']['engineering']['minor'],
        ],
        'live_pilot_active' => false,
    ], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT).PHP_EOL);
    echo "Verified the second operator published the Excavation template and configuration, the original pins remained intact, and the new Excavation Permit uses ₱725.00.\n";
}

if ($demolitionTreasury || $demolitionCorrection || $demolitionApprovedCorrection || $excavationCorrection || $excavationApprovedCorrection || (($excavationIssued || $demolitionIssued) && $issuedOutcome === 'final_unpaid')) {
    $afterApproval = $demolitionApprovedCorrection || $excavationApprovedCorrection || $excavationIssued || $demolitionIssued;
    $kind = $demolition ? 'debris_management_plan' : 'site_restoration_plan';
    $reviewReference = match (true) {
        $demolition && $afterApproval => 'TEST-ENG-REREVIEW: Revised debris management plan accepted',
        $demolition => 'TEST-ENG-REVIEW: Revised debris management plan accepted',
        $afterApproval => 'TEST-ENG-REREVIEW: Revised restoration plan accepted',
        default => 'TEST-ENG-REVIEW: Revised restoration plan accepted',
    };
    $correction = DB::table('permit_building_document_corrections')->where('application_id', $application)->sole();
    $original = hash_file('sha256', $directory.'/'.$kind.'.pdf');
    $replacement = hash_file('sha256', $directory.'/'.$kind.'_revised.pdf');
    $expectedReview = array_replace($pin['building']['document_hashes'], [$kind => $replacement]);
    if ((int) $correction->id !== $result['correction'] || $correction->kind !== $kind
        || (! $afterApproval && $correction->superseded_assessment_id !== null) || (int) $correction->work_id !== (int) $work->id
        || (int) $correction->requested_by !== $fixture['engineering'] || (int) $correction->reviewed_by !== $fixture['engineering']
        || $correction->previous_hash !== $original || $correction->replacement_hash !== $replacement
        || ! $correction->resubmitted_at || ! $correction->reviewed_at || $correction->reviewed_at < $correction->resubmitted_at
        || $correction->review_reference !== $reviewReference
        || $pin['building']['document_hashes'][$kind] !== $original
        || $snapshot['building']['reviewed_document_hashes'] !== $expectedReview
        || hash('sha256', $service->document($application, $kind, 'original')) !== $original
        || DB::table('business_permit_assessments')->where('application_id', $application)->count() !== ($afterApproval ? 2 : 1)) {
        throw new RuntimeException($service::NAME.' correction did not preserve the original PDF or prove which replacement Engineering reviewed.');
    }
    echo 'Verified the '.$service::NAME.' replacement audit, retained original PDF and ₱'.$amount." approved assessment with reviewed PDF hashes.\n";
}

if ($riverglen) {
    $newPin = app(PermitRulePin::class)->find($result['newApplication']);
    $template = json_decode($issuance->template_snapshot, true, flags: JSON_THROW_ON_ERROR);
    $originalRules = DB::table('permit_rule_revisions')->find($pin['revision_id']);
    $operators = DB::table('admins')->pluck('id', 'email');
    $publishedTemplate = DB::table('permit_pdf_templates')->find($result['templateId']);
    if ((int) $publishedTemplate->created_by !== (int) $operators['preparer@recording.test']
        || (int) $publishedTemplate->published_by !== (int) $operators['verifier@recording.test']
        || (int) $originalRules->published_by !== (int) $operators['verifier@recording.test']) {
        throw new RuntimeException('The draft creator and the operator who reviewed and published it must be different.');
    }
    echo "Verified the first-operator draft and second-operator template and fee publication.\n";
    if ($originalRules->municipality_key !== 'riverglen-development'
        || array_keys($pin['building']['document_hashes']) !== ['site_plan', 'construction_scope']
        || $pin['building']['document_hashes']['construction_scope'] !== hash_file('sha256', $directory.'/construction_scope.pdf')
        || $snapshot['building']['document_hashes'] !== $pin['building']['document_hashes']
        || (int) $newPin['revision_id'] !== $result['replacementRevision']
        || $newPin['fees']['engineering']['minor'] !== 57500
        || array_keys($newPin['building']['document_hashes']) !== BuildingPermits::DEFAULT_DOCUMENTS
        || isset($newPin['building']['template'])
        || $template['heading'] !== 'Building Permit'
        || (int) $template['admin_version_id'] !== $result['templateId']
        || (int) $template['admin_version_id'] !== (int) $pin['building']['template']['id']
        || $template['background_hash'] !== hash_file('sha256', $fixture['artwork'])) {
        throw new RuntimeException('Riverglen failed to preserve the old document and template selections or use the replacement rules for new applications.');
    }
    $adminName = fn ($id) => DB::table('admins')->where('id', $id)->value('name');
    file_put_contents($directory.'/Riverglen operator audit.json', json_encode([
        'draft_created_by' => $adminName($publishedTemplate->created_by),
        'template_published_by' => $adminName($publishedTemplate->published_by),
        'first_configuration_published_by' => $adminName($originalRules->published_by),
        'template_id' => $publishedTemplate->id,
        'first_revision' => $pin['revision_id'], 'first_fee_minor' => $fixture['amountMinor'],
        'replacement_revision' => $newPin['revision_id'], 'replacement_fee_minor' => $newPin['fees']['engineering']['minor'],
        'live_pilot_active' => false,
    ], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT).PHP_EOL);
    echo "Verified Riverglen’s original ₱425.00 pin and the new application’s ₱575.00 pin, document requirements, and template.\n";
}

if ($treasury = $result['treasury'] ?? null) {
    $increase = $treasury['mode'] === 'increase';
    $serviceKey = $demolition ? 'demolition' : ($excavation ? 'excavation' : 'building');
    $adjustment = DB::table('permit_renewal_treasury_adjustments')->where('application_id', $application)->sole();
    $evidence = json_decode($adjustment->evidence, true, flags: JSON_THROW_ON_ERROR);
    $supplements = DB::table('business_permit_receipts')->where('renewal_adjustment_id', $adjustment->id);
    $resolutions = DB::table('permit_renewal_treasury_resolutions')->where('adjustment_id', $adjustment->id);
    if ($adjustment->status !== 'reconciled' || (int) $adjustment->original_minor !== $fixture['amountMinor']
        || (int) $adjustment->revised_minor !== $fixture['amountMinor'] + ($increase ? 5000 : -5000)
        || (int) $adjustment->delta_minor !== ($increase ? 5000 : -5000)
        || (int) $adjustment->revision_id !== $result['pinnedRevision']
        || (int) $adjustment->payment_id !== (int) $payment->id || (int) $collection->amount_minor !== $fixture['amountMinor']
        || $adjustment->assessment_hash !== $assessment->approved_hash || $receipt->receipt_number !== $result['receipt']
        || $evidence['service'] !== $serviceKey || $evidence['authority'] !== $treasury['authority']
        || $evidence['receipt_ids'] !== [$receipt->id]
        || DB::table('business_permit_payment_requests')->where('assessment_id', $assessment->id)->count() !== 1) {
        throw new RuntimeException($service::NAME.' correction did not preserve its original checkout or pinned Treasury evidence.');
    }
    if ($increase) {
        $supplement = $supplements->sole();
        if ($supplement->receipt_group !== $serviceKey.'-supplement' || (int) $supplement->amount_minor !== 5000
            || (int) $supplement->collection_id !== (int) $collection->id || $supplement->receipt_number !== $treasury['reference']
            || (int) $adjustment->confirmed_minor !== 5000 || $resolutions->exists()
            || $adjustment->simulation_reference !== 'SIM-'.strtoupper($serviceKey).'-SUPPLEMENT-'.$adjustment->id) {
            throw new RuntimeException('The supplemental payment and receipt must reconcile exactly once.');
        }
    } else {
        $resolution = $resolutions->sole();
        if ($resolution->disposition !== $treasury['mode'] || (int) $resolution->amount_minor !== 5000
            || $resolution->reference !== $treasury['reference'] || $supplements->exists()
            || $adjustment->simulation_reference !== null) {
            throw new RuntimeException('The overpayment must resolve once through the chosen Treasury decision.');
        }
    }
    echo "Verified the project permit Treasury correction, original records, and duplicate-free retries.\n";
}

echo "Verified the pinned revision, completed Engineering and staff workflow, paid invoice, Treasury receipt, and released PDF. Live pilot inactive.\n";
