<?php

use App\Domain\BusinessPermits\ApplicationStatus;
use App\Domain\BusinessPermits\ApplicationWorkflow;
use App\Domain\BusinessPermits\AssessmentWorkflow;
use App\Domain\BusinessPermits\InstantCheckout;
use App\Domain\BusinessPermits\LocalPermitSimulation;
use App\Domain\BusinessPermits\OfficeCoordination;
use App\Domain\BusinessPermits\PaymentWorkflow;
use App\Domain\BusinessPermits\PermitIssuanceWorkflow;
use App\Domain\BusinessPermits\PermitReleaseWorkflow;
use App\Domain\BusinessPermits\PilotActivation;
use App\Domain\BusinessPermits\StaffWorkflowExecution;
use App\Domain\BusinessPermits\TreasuryWorkflow;
use App\Domain\BusinessPermits\WorkflowDefinitionRepository;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Webkul\Customer\Models\Customer;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

if (PHP_SAPI !== 'cli' || ! LocalPermitSimulation::enabledForLocalStorefront()) {
    throw new RuntimeException('The rehearsal requires local lgu.test with PERMIT_LOCAL_SIMULATION enabled.');
}

$mode = $argv[1] ?? '';
$action = $argv[2] ?? '';
$ipil = getenv('LGU_REHEARSAL_IPIL_V3') === '1';
$token = getenv('LGU_REHEARSAL_TOKEN') ?: '';
if (! in_array($mode, ['self-service', 'office', 'staff'], true) || ($ipil && $mode !== 'staff') || ! preg_match('/\A[a-f0-9]{24}\z/', $token)) {
    throw new RuntimeException('Invalid rehearsal request.');
}

$cache = Cache::store('database');
$key = 'local-permit-rehearsal:run:'.$token;
$lock = 'local-permit-rehearsal:lock';
$reference = 'DEV-REHEARSAL-'.$token;
$pilot = app(PilotActivation::class);
$revision = (int) config('permit-workflow.simulation.revision_id');
$sku = $mode === 'office' ? 'MAYOR-MANUFACTURER-2' : 'MAYOR-MANUFACTURER-1';
$expires = now()->addMinutes(10);
$state = $cache->get($key);
$reply = fn (array $data) => print json_encode($data, JSON_THROW_ON_ERROR);

if ($action === 'stop') {
    $activation = DB::table('permit_pilot_activations')->where('authority_reference', $reference)->first();
    if ($activation) {
        $pilot->deactivate((int) $activation->id, (int) $activation->activated_by);
    }
    if ($state && $mode === 'staff') {
        $cache->forget(LocalPermitSimulation::staffScopeKey($state['customer']));
    }
    $cache->forget($key);
    $cache->restoreLock($lock, $token)->release();
    $reply(['inactive' => $pilot->current() === null]);

    return;
}

if ($action === 'start') {
    if (! $cache->lock($lock, 900, $token)->get()) {
        throw new RuntimeException('Another local rehearsal is already running.');
    }
    $password = getenv('LGU_REHEARSAL_PASSWORD') ?: '';
    if (! preg_match('/\A[a-f0-9]{48}\z/', $password) || $pilot->current() !== null) {
        throw new RuntimeException('The rehearsal needs an inactive pilot and a fresh test applicant.');
    }

    $state = DB::transaction(function () use ($cache, $key, $mode, $ipil, $password, $token, $revision, $reference, $expires, $pilot) {
        $municipality = DB::table('permit_rule_revisions')->where('id', $revision)->value('municipality_key');
        if (! $municipality) {
            throw new RuntimeException('Configure the local development rule revision before running a rehearsal.');
        }

        $admin = DB::table('admins')->join('roles', 'roles.id', '=', 'admins.role_id')->where('admins.status', true)
            ->where('roles.permission_type', 'all')->orderBy('admins.id')->value('admins.id');
        if (! $admin) {
            throw new RuntimeException('An active local administrator is required.');
        }

        $email = 'permit-rehearsal-'.$token.'@example.test';
        $customer = Customer::query()->create([
            'first_name' => 'TEST Only', 'last_name' => 'Permit Rehearsal', 'email' => $email,
            'password' => Hash::make($password), 'channel_id' => core()->getCurrentChannel()->id,
            'status' => true, 'is_verified' => true,
        ]);
        $activation = null;
        $expectedHash = null;
        if ($mode === 'staff') {
            $published = DB::table('permit_workflow_definitions')->where('municipality_key', $municipality)
                ->where('workflow', 'staff_permit')->whereNotNull('published_at');
            if ($ipil) {
                $expectedHash = '8ae96d842a245b660e845b895f248feefc385142a83e95dcdea756d06a88cfba';
                $source = app_path('Domain/BusinessPermits/Definitions/staff-permit.v3.yaml');
                $record = $published->where('version', 3)->first();
                if (! $record || ! is_file($source) || hash_file('sha256', $source) !== $expectedHash
                    || $record->definition_hash !== $expectedHash || hash('sha256', $record->definition) !== $expectedHash) {
                    throw new RuntimeException('The published Ipil staff workflow v3 must match the exact repository YAML and SHA-256.');
                }
                $definition = $record->id;
            } else {
                $definition = $published->latest('version')->value('id');
            }
            if (! $definition) {
                $repository = app(WorkflowDefinitionRepository::class);
                $yaml = file_get_contents(app_path('Domain/BusinessPermits/Definitions/staff-permit.v1.yaml'));
                $definition = $repository->storeDraft($municipality, $yaml, (int) $admin);
                $repository->publish($definition, (int) $admin);
            }
            $cache->put(LocalPermitSimulation::staffScopeKey($customer->id), $definition, $expires);
        } else {
            $officeDefinition = DB::table('permit_workflow_definitions')->where('municipality_key', $municipality)
                ->where('workflow', 'office_permit')->whereNotNull('published_at')->latest('version')->value('id');
            $policy = LocalPermitSimulation::checkoutPolicy($revision, 'MAYOR-MANUFACTURER-1');
            if (! $policy) {
                throw new RuntimeException('Configure the local instant workflow before running a rehearsal.');
            }
            if (! DB::table('permit_receipt_stock')->where('pool', $policy['pool'])->whereNull('receipt_id')->exists()) {
                DB::table('permit_receipt_stock')->insert(['pool' => $policy['pool'], 'number' => 'DEV-R16-REHEARSAL-'.strtoupper($token)]);
            }

            $activation = $pilot->activate($revision, $officeDefinition, $reference, (int) $admin, $expires, $customer->id);
            $definition = $mode === 'office' ? $officeDefinition : $policy['definition_id'];
        }

        $state = ['email' => $email, 'customer' => $customer->id, 'activation' => $activation,
            'definition' => (int) $definition, 'municipality' => $municipality, 'admin' => (int) $admin, 'mode' => $mode,
            'expected_hash' => $expectedHash];
        $cache->put($key, $state, $expires);

        return $state;
    });
    $reply($state);

    return;
}

if (! $state || $state['mode'] !== $mode || (int) $pilot->current()?->id !== (int) $state['activation']
    || ! preg_match('/\A[1-9][0-9]*\z/', $argv[3] ?? '')) {
    throw new RuntimeException('The rehearsal application or its temporary scope is unavailable.');
}

$id = (int) $argv[3];
$application = DB::table('business_permit_applications as application')
    ->join('permit_workflow_runs as run', 'run.application_id', '=', 'application.id')
    ->join('permit_workflow_definitions as definition', 'definition.id', '=', 'run.definition_id')
    ->leftJoin('permit_application_rule_pins as pin', 'pin.application_id', '=', 'application.id')
    ->where('application.id', $id)->where('application.customer_id', $state['customer'])->where('application.fee_sku', $sku)
    ->whereColumn('run.definition_hash', 'definition.definition_hash')->where('run.definition_id', $state['definition'])
    ->where('pin.pilot_activation_id', $state['activation'])
    ->sole(['pin.premises_altered', 'pin.revision_id', 'run.completed_at', 'run.definition_hash', 'definition.version']);
if ($ipil && ((int) $application->version !== 3 || $application->definition_hash !== $state['expected_hash'])) {
    throw new RuntimeException('The application is not pinned to the exact published Ipil staff workflow v3.');
}
if ($state['activation'] && ((int) $application->revision_id !== $revision || (bool) $application->premises_altered !== ($mode === 'office'))) {
    throw new RuntimeException('The submitted application does not match the rehearsal rules.');
}

$payment = fn () => DB::table('business_permit_payment_requests as payment')
    ->join('business_permit_assessments as assessment', 'assessment.id', '=', 'payment.assessment_id')
    ->where('assessment.application_id', $id)->where('payment.currency', 'PHP')->where('payment.amount_minor', 500)
    ->sole(['payment.id', 'payment.status', 'payment.attempt_reference', 'payment.provider_collected_minor']);

if ($action === 'verify') {
    $confirmed = $payment();
    if (! $application->completed_at || $confirmed->status !== 'provider_confirmed' || (int) $confirmed->provider_collected_minor !== 500) {
        throw new RuntimeException('The pinned workflow did not complete with exactly PHP 5.00 collected.');
    }
    $reply(['application' => $id, 'definition' => $state['definition'], 'version' => (int) $application->version, 'hash' => $application->definition_hash]);

    return;
}

if ($mode === 'self-service') {
    if ($action !== 'fulfill' || $payment()->status !== 'awaiting_payment') {
        throw new RuntimeException('The self-service test payment is not ready for reconciliation.');
    }
    app(InstantCheckout::class)->process($id);
    $reply(['fulfilled' => true]);

    return;
}

// Use the development accounts with their commissioned authorities. Do not change staff roles or memberships.
$actors = [];
$permissions = [
    'preparer' => ['business-permits', 'permit-assessments', 'permit-payments', 'permit-treasury'],
    'verifier' => ['permit-assessments.verify'],
    'approver' => ['business-permits', 'permit-assessments.approve', 'permit-release', 'permit-release.authorize', 'permit-release.issue', 'permit-release.release'],
];
foreach ($permissions as $role => $required) {
    $actor = DB::table('admins')->join('roles', 'roles.id', '=', 'admins.role_id')
        ->where('admins.email', "lgu-r16-{$role}@example.test")->where('admins.status', true)
        ->where('roles.permission_type', 'custom')->sole(['admins.id', 'admins.name', 'roles.permissions']);
    if (array_diff($required, json_decode($actor->permissions, true, flags: JSON_THROW_ON_ERROR))) {
        throw new RuntimeException("The test {$role} is missing a required permission.");
    }
    $actors[$role] = $actor;
}
if (count(array_unique(array_column($actors, 'id'))) !== 3) {
    throw new RuntimeException('The rehearsal requires three distinct test staff accounts.');
}
['preparer' => $preparer, 'verifier' => $verifier, 'approver' => $approver] = $actors;
$office = $mode === 'office'
    ? DB::table('permit_offices')->where('municipality_key', $state['municipality'])->where('code', 'engineering')->where('active', true)->sole()
    : null;

if ($action === 'review') {
    DB::transaction(function () use ($id, $preparer, $office) {
        $review = app(ApplicationWorkflow::class);
        $review->review($id, ApplicationStatus::UnderReview, $preparer->id, $preparer->name, null);
        $review->review($id, ApplicationStatus::Reviewed, $preparer->id, $preparer->name, 'TEST ONLY rehearsal review.');
        $expected = $office ? 'collect_office_orders' : 'prepare_assessment';
        if (app(StaffWorkflowExecution::class)->currentAction($id) !== $expected) {
            throw new RuntimeException('The application did not reach its next review step.');
        }
    });
    $reply(['reviewed' => true]);
} elseif ($action === 'assess') {
    $paymentId = DB::transaction(function () use ($id, $office, $approver, $verifier, $preparer) {
        if ($office) {
            $engineering = app(OfficeCoordination::class);
            $engineering->correctClassification($id, $office->id, $approver->id, 'MAYOR-MANUFACTURER-1', 'TEST ONLY: simulated site visit confirmed Micro industry.');
            $engineering->order($id, $office->id, $approver->id, '0.00', 'TEST ONLY: site visit completed with no charge.');
        }
        $assessment = app(AssessmentWorkflow::class);
        $assessmentId = $assessment->start($id, $preparer->id, $preparer->name);
        if (! $office) {
            $assessment->addLine($assessmentId, ['description' => 'TEST ONLY synthetic permit fee', 'amount' => '5.00',
                'source_reference' => 'DEV-REHEARSAL-'.$id], $preparer->id, $preparer->name);
        }
        $assessment->submit($assessmentId, $preparer->id, $preparer->name);
        $assessment->verify($assessmentId, $verifier->id, $verifier->name);
        $assessment->approve($assessmentId, $approver->id, $approver->name);
        $paymentId = app(PaymentWorkflow::class)->prepare($assessmentId, $preparer->id);
        if ((int) DB::table('business_permit_payment_requests')->find($paymentId)->amount_minor !== 500) {
            throw new RuntimeException('The approved assessment is not PHP 5.00.');
        }

        return $paymentId;
    });
    $reply(['payment' => $paymentId]);
} elseif ($action === 'receipt') {
    $confirmed = $payment();
    if ($confirmed->status !== 'provider_confirmed' || (int) $confirmed->provider_collected_minor !== 500
        || ! str_starts_with($confirmed->attempt_reference ?? '', $office ? 'SIM-R16-' : 'SIM-STAFF-')) {
        throw new RuntimeException('A confirmed synthetic PHP 5.00 payment is required before recording the test receipt.');
    }
    $receipt = 'DEV-REHEARSAL-'.$id;
    DB::transaction(function () use ($confirmed, $preparer, $receipt) {
        $treasury = app(TreasuryWorkflow::class);
        $treasury->recordCollection($confirmed->id, $preparer->id, $preparer->name);
        $treasury->recordReceipt($confirmed->id, $receipt, now()->toDateString(), $preparer->id, $preparer->name);
    });
    $reply(compact('receipt'));
} elseif ($action === 'release') {
    $permit = 'TEST-REHEARSAL-'.$id;
    DB::transaction(function () use ($id, $office, $approver, $permit) {
        if ($office) {
            app(OfficeCoordination::class)->certify($id, $office->id, $approver->id, 'TEST ONLY: simulated Engineering certification.');
        }
        $release = app(PermitReleaseWorkflow::class);
        $release->authorize($id, 'DEV-REHEARSAL-AUTH-'.$id, true, $approver->id, $approver->name);
        $today = now()->toDateString();
        app(PermitIssuanceWorkflow::class)->issue($id, [
            'permit_number' => $permit, 'issued_on' => $today, 'valid_from' => $today,
            'valid_until' => now()->addDays(29)->toDateString(), 'municipality' => 'Test Municipality',
            'signatory_name' => 'Test Signatory', 'signatory_title' => 'Development only',
            'heading' => 'TEST Business Permit', 'statement' => 'Synthetic development permit with no municipal authority.',
            'issue_confirmed' => true,
        ], $approver->id, $approver->name);
        $release->release($id, $permit, 'TEST Only Permit Rehearsal', $approver->id, $approver->name);
    });
    $reply(compact('permit'));
} else {
    throw new RuntimeException('Unsupported rehearsal action.');
}
