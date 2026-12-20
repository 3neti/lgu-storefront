<?php

use App\Domain\BusinessPermits\CommissioningRulePublication;
use App\Domain\BusinessPermits\LocalPermitSimulation;
use App\Domain\BusinessPermits\PermitRenewals;
use App\Domain\BusinessPermits\PermitRulePin;
use App\Domain\BusinessPermits\PilotActivation;
use App\Domain\BusinessPermits\WorkflowDefinitionRepository;
use App\Domain\BusinessPermits\XChangePartnerClient;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use SimpleSoftwareIO\QrCode\Generator;
use Webkul\Sales\Repositories\InvoiceRepository;

require_once __DIR__.'/permit-recording-database-guard.php';

$driver = getenv('DB_CONNECTION') ?: 'mysql';
$database = getenv('DB_DATABASE') ?: '';
if (php_sapi_name() !== 'cli-server' || getenv('APP_ENV') !== 'testing' || ! isPermitRecordingDatabase($driver, $database)) {
    http_response_code(403);
    exit('This router is restricted to a disposable local recording database.');
}

if ($_SERVER['REQUEST_URI'] === '/__recording_identity') {
    header('Content-Type: text/plain');
    echo getenv('DB_DATABASE');

    return true;
}

$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$public = realpath(__DIR__.'/../../public');
$runtime = getenv('PERMIT_WALKTHROUGH_RUNTIME_ROOT');
$documentRoot = $runtime ? $_SERVER['DOCUMENT_ROOT'] : $public;
$uploadedAssets = $runtime ? realpath($runtime.'/storage/app/public') : false;
$file = realpath($documentRoot.$path);
if ($path !== '/' && $file && (str_starts_with($file, $public.DIRECTORY_SEPARATOR)
    || ($uploadedAssets && str_starts_with($file, $uploadedAssets.DIRECTORY_SEPARATOR)))
    && is_file($file)) {
    return false;
}

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
if (DB::connection()->getDriverName() !== $driver || DB::connection()->getDatabaseName() !== $database) {
    throw new RuntimeException('The recording server is not connected to the disposable database.');
}
if (getenv('PERMIT_WALKTHROUGH_MODE')) {
    if ($driver !== 'sqlite' || getenv('PERMIT_RECORDING_PROFILE') !== 'blank-store'
        || config('services.x_change_qr.enabled') || app(PilotActivation::class)->current()
        || ($_SERVER['REQUEST_METHOD'] === 'POST'
            && $path === '/'.trim(config('app.admin_url'), '/').'/permit-workflow/pilot/activate')) {
        http_response_code(403);

        return true;
    }

    config([
        'permit-walkthrough.actions' => \App\Domain\BusinessPermits\PermitWalkthroughActions::load(getenv('PERMIT_WALKTHROUGH_ACTIONS') ?: null),
        'permit-walkthrough.supporting_documents' => true,
        'permit-walkthrough.step' => DB::table('permit_workflow_runs')->latest('application_id')->value('step'),
    ]);
}
$app->singleton(XChangePartnerClient::class, fn () => new class extends XChangePartnerClient
{
    public function enabled(): bool
    {
        return true;
    }

    public function issue(object $payment, string $secret): string
    {
        return 'SIMULATED-PAYMENT';
    }

    public function attempt(object $payment, string $code): array
    {
        return ['reference' => 'SIMULATED-PAYMENT', 'expires_at' => now()->addHour()->toIso8601String(), 'image' => base64_encode((string) (new Generator)->format('png')->size(300)->margin(4)->generate('SIMULATED ONLY - NOT A PAYMENT'))];
    }

    public function inquiry(object $payment, string $code): array
    {
        return ['target_amount_minor' => (int) $payment->amount_minor, 'collected_total_minor' => (int) $payment->amount_minor, 'is_fully_collected' => true, 'is_terminal' => true];
    }
});
Http::preventStrayRequests();
$profile = getenv('PERMIT_RECORDING_PROFILE');
if ($profile === 'demolition-permit' && getenv('PERMIT_RECORDING_TREASURY_EXCEPTIONS') === '1'
    && ($_SERVER['HTTP_X_PERMIT_REHEARSAL_INVOICE_UNAVAILABLE'] ?? null) === '1') {
    $app->bind(InvoiceRepository::class, fn () => new class(app()) extends InvoiceRepository
    {
        public function create(array $data, $invoiceState = null, $orderState = null)
        {
            throw new RuntimeException('Simulated invoice write failure.');
        }
    });
}

if (in_array($profile, ['building-browser', 'riverglen-building', 'excavation-permit', 'demolition-permit', 'demolition-corrections', 'demolition-approved-corrections', 'demolition-issued-qr', 'demolition-treasury', 'excavation-corrections', 'excavation-approved-corrections', 'excavation-issued-qr', 'excavation-treasury', 'building-corrections', 'building-approved-corrections', 'building-issued-qr', 'building-treasury'], true)) {
    $app->singleton(XChangePartnerClient::class, fn () => new class extends LocalPermitSimulation
    {
        public function enabled(): bool
        {
            return true;
        }

        private function businessReference(object $payment): ?string
        {
            if (getenv('PERMIT_RECORDING_PROFILE') !== 'demolition-permit'
                || getenv('PERMIT_RECORDING_FOUR_SERVICES') !== '1' || getenv('PERMIT_RECORDING_FULFILL_ALL') !== '1') {
                return null;
            }
            $assessment = DB::table('business_permit_assessments')->where('status', 'approved')->find($payment->assessment_id);
            $pin = $assessment ? app(PermitRulePin::class)->find($assessment->application_id) : null;

            return isset($pin['fixed_business_lines']) && $pin['sku'] === 'MAYOR-MANUFACTURER-1'
                ? 'SIM-FOUR-SERVICES-'.$payment->id : null;
        }

        public function renewalCheckoutEnabled(object $assessment): bool
        {
            if (getenv('PERMIT_RECORDING_PROFILE') !== 'demolition-permit' || getenv('PERMIT_RECORDING_FOUR_SERVICES') !== '1'
                || getenv('PERMIT_RECORDING_FULFILL_ALL') !== '1' || getenv('PERMIT_RECORDING_RENEW_BUSINESS') !== '1'
                || $assessment->currency !== 'PHP' || $assessment->status !== 'approved'
                || app(PilotActivation::class)->current() !== null) {
                return false;
            }
            $pin = app(PermitRulePin::class)->find($assessment->application_id);

            return isset($pin['renewal']) && $pin['sku'] === 'MAYOR-MANUFACTURER-1' && $pin['pilot_activation_id'] === null;
        }

        public function issue(object $payment, string $secret): string
        {
            return $this->businessReference($payment) ?? parent::issue($payment, $secret);
        }

        public function attempt(object $payment, string $code): array
        {
            if ($code === $this->businessReference($payment)) {
                return ['reference' => $code, 'expires_at' => now()->addHour()->toIso8601String(),
                    'image' => base64_encode((string) (new Generator)->format('png')->size(240)->margin(4)->generate('SIMULATED ONLY - NO PAYMENT: '.$code))];
            }

            return parent::attempt($payment, $code);
        }

        public function checkRenewalSupplement(object $adjustment): array
        {
            $result = parent::checkRenewalSupplement($adjustment);
            if (in_array(getenv('PERMIT_RECORDING_PROFILE'), ['building-treasury', 'excavation-treasury', 'demolition-treasury'], true)
                && ($_SERVER['HTTP_X_PERMIT_REHEARSAL_SHORT_SUPPLEMENT'] ?? null) === '1') {
                $result['collected_total_minor']--;
            }

            return $result;
        }

        public function inquiry(object $payment, string $code): array
        {
            if ($code === $this->businessReference($payment)) {
                return ['target_amount_minor' => (int) $payment->amount_minor, 'collected_total_minor' => (int) $payment->amount_minor,
                    'is_fully_collected' => true, 'is_terminal' => true];
            }
            $result = parent::inquiry($payment, $code);
            if (getenv('PERMIT_RECORDING_PROFILE') === 'demolition-permit'
                && getenv('PERMIT_RECORDING_TREASURY_EXCEPTIONS') === '1'
                && ($_SERVER['HTTP_X_PERMIT_REHEARSAL_SHORT_PAYMENT'] ?? null) === '1') {
                $result['collected_total_minor']--;

                return $result;
            }

            if (! in_array(getenv('PERMIT_RECORDING_PROFILE'), ['building-issued-qr', 'excavation-issued-qr', 'demolition-issued-qr'], true)
                || (int) DB::table('business_permit_assessments')->where('id', $payment->assessment_id)->value('revision') !== 1) {
                return $result;
            }

            return match (getenv('PERMIT_RECORDING_BUILDING_OUTCOME')) {
                'confirmed' => $result,
                'pending' => array_replace($result, ['collected_total_minor' => 0, 'is_fully_collected' => false, 'is_terminal' => false]),
                'final_unpaid' => array_replace($result, ['collected_total_minor' => 0, 'is_fully_collected' => false, 'cannot_accept_payment' => true]),
                default => throw new RuntimeException('Choose a supported project permit rehearsal outcome.'),
            };
        }
    });
}

if (in_array($profile, ['fresh-fish-renewal', 'egg-dealer-renewal-band', 'egg-dealer-renewal-formula', 'paired-renewal', 'riverglen-renewal', 'riverglen-prior-renewal', 'riverglen-broader-renewal', 'renewal-fee-editor', 'renewal-correction', 'renewal-supplemental-receipt', 'renewal-issued-qr', 'renewal-treasury-decrease'], true)) {
    $revision = app(PermitRenewals::class)->selectedRevisionId();
    $assessment = DB::table('business_permit_assessments as assessment')
        ->join('permit_application_rule_pins as pin', 'pin.application_id', '=', 'assessment.application_id')
        ->join('business_permit_applications as application', 'application.id', '=', 'assessment.application_id')
        ->where(fn ($source) => $source->whereNotNull('application.renews_issuance_id')->orWhereNotNull('application.renews_prior_import_id'))
        ->when($profile !== 'renewal-correction', fn ($query) => $query->where('pin.revision_id', $revision))->where('assessment.status', 'approved')->pluck('assessment.id');
    config(['permit-workflow.simulation.renewal_assessment_id' => $assessment->count() === 1 ? (int) $assessment->sole() : null]);
    if ($profile === 'renewal-issued-qr') {
        $revisionNumber = $assessment->count() === 1
            ? DB::table('business_permit_assessments')->where('id', $assessment->sole())->value('revision')
            : null;
        $outcome = getenv('PERMIT_RECORDING_RENEWAL_OUTCOME');
        if (! in_array($outcome, ['confirmed', 'final_unpaid', 'pending'], true)) {
            throw new RuntimeException('Choose a supported issued QR rehearsal outcome.');
        }
        config(['permit-workflow.simulation.renewal_inquiry' => (int) $revisionNumber === 1 ? $outcome : 'confirmed']);
    }
    $app->singleton(XChangePartnerClient::class, fn () => new class extends LocalPermitSimulation
    {
        public function enabled(): bool
        {
            return $this->renewalEnvironmentEnabled();
        }

        protected function supportsRenewalSku(string $sku): bool
        {
            return parent::supportsRenewalSku($sku)
                || (getenv('PERMIT_RECORDING_PROFILE') === 'riverglen-broader-renewal' && $sku === 'MAYOR-BANK-1');
        }

        protected function renewalEnvironmentEnabled(): bool
        {
            // This router has already verified the testing environment and disposable database.
            return (int) config('permit-workflow.simulation.renewal_assessment_id') > 0;
        }
    });
}
$commissioned = $profile === 'commissioned';
$development = $profile === 'development';
if (in_array($profile, ['instant', 'commissioned', 'development'], true)) {
    $db = DB::class;
    $definitionId = $db::table('permit_workflow_definitions')->where('workflow', 'instant_permit')
        ->where('municipality_key', 'browser-test')->whereNotNull('published_at')->latest('version')->value('id');
    if (! $definitionId && ! $development) {
        $repository = $app->make(WorkflowDefinitionRepository::class);
        $definitionId = $repository->storeDraft('browser-test', file_get_contents(app_path('Domain/BusinessPermits/Definitions/instant-permit.v1.yaml')), 1);
        $repository->publish($definitionId, 1);
        $db::table('permit_receipt_stock')->insert(['pool' => 'browser-test', 'number' => 'TEST-001']);
        if ($commissioned) {
            $db::table('permit_receipt_stock')->insert(['pool' => 'browser-test', 'number' => 'TEST-002']);
        }
    }
    $policy = [
        'definition_id' => $definitionId,
        'amount' => $development || $commissioned ? '5.00' : '12.34',
        'authority' => $development ? 'DEV-ONLY-LOCAL-MICRO-001' : 'TEST ONLY',
        'municipality' => 'Test Municipality', 'signatory_name' => 'Test Mayor', 'signatory_title' => 'Mayor',
        'heading' => 'TEST Permit', 'statement' => 'Simulated browser acceptance fixture', 'receipt_heading' => 'TEST Receipt',
        'pool' => 'browser-test', 'permit_prefix' => 'TEST-INSTANT', 'valid_days' => 30,
    ] + ($development ? ['system_actor' => 'municipal-permit-system'] : ['preparer' => 1, 'verifier' => 2, 'approver' => 3]);
    config(['permit-workflow.instant' => ['MAYOR-MANUFACTURER-1' => $policy]]);
    if ($commissioned) {
        config(['permit-workflow.rule_revision_id' => null, 'permit-workflow.rule_office_definition_id' => null]);
        config(['permit-workflow.instant.MAYOR-MANUFACTURER-2' => array_replace($policy, ['amount' => '7.50'])]);
        if (! $db::table('permit_offices')->where('municipality_key', 'browser-test')->exists()) {
            $db::table('permit_offices')->insert(['municipality_key' => 'browser-test', 'code' => 'treasury', 'name' => 'Treasury']);
            $engineering = $db::table('permit_offices')->insertGetId(['municipality_key' => 'browser-test', 'code' => 'engineering', 'name' => 'Engineering']);
            $db::table('permit_office_memberships')->insert(['office_id' => $engineering, 'admin_id' => 3]);
        }
        if ($path === '/__commissioned_state' && $_SERVER['REQUEST_METHOD'] === 'GET') {
            header('Content-Type: application/json');
            echo json_encode($db::table('permit_application_rule_pins as pins')
                ->join('business_permit_applications as applications', 'applications.id', '=', 'pins.application_id')
                ->join('permit_workflow_runs as runs', 'runs.application_id', '=', 'applications.id')
                ->join('permit_workflow_definitions as definition', 'definition.id', '=', 'runs.definition_id')
                ->leftJoin('permit_office_routings as routing', 'routing.application_id', '=', 'applications.id')
                ->leftJoin('permit_office_work as work', 'work.routing_id', '=', 'routing.id')
                ->leftJoin('permit_office_assignment_events as assignment', fn ($join) => $join->on('assignment.work_id', '=', 'work.id')
                    ->whereRaw('assignment.id = (select max(history.id) from permit_office_assignment_events as history where history.work_id = work.id)'))
                ->leftJoin('permit_classification_corrections as correction', fn ($join) => $join->on('correction.application_id', '=', 'applications.id')
                    ->whereRaw('correction.id = (select max(history.id) from permit_classification_corrections as history where history.application_id = applications.id)'))
                ->leftJoin('business_permit_assessments as assessment', 'assessment.application_id', '=', 'applications.id')
                ->leftJoin('business_permit_payment_requests as payments', 'payments.assessment_id', '=', 'assessment.id')
                ->orderBy('applications.id')->get([
                    'applications.fee_sku', 'pins.revision_id', 'pins.pilot_activation_id', 'pins.premises_altered',
                    'correction.corrected_sku', 'correction.reason as correction_reason',
                    'assessment.submitted_total', 'assessment.status as assessment_status',
                    'work.office_name', 'work.ordered_at', 'work.certified_at', 'assignment.kind as assignment',
                    'assignment.assignee_id', 'assignment.reason', 'payments.status as payment_status',
                    'payments.provider_collected_minor', 'runs.definition_id', 'runs.definition_hash',
                    'runs.completed_at', 'definition.definition as published_yaml',
                ]), JSON_THROW_ON_ERROR);

            return true;
        }
    }
    if ($development) {
        config(['permit-workflow.rule_revision_id' => null, 'permit-workflow.rule_office_definition_id' => null]);
        if ($path === '/__development_fixture' && $_SERVER['REQUEST_METHOD'] === 'GET') {
            $revision = $db::table('permit_rule_revisions')->where('municipality_key', 'browser-test')->value('id');
            if (! $revision) {
                $db::table('permit_offices')->insert(['municipality_key' => 'browser-test', 'code' => 'treasury', 'name' => 'Treasury']);
                $db::table('permit_receipt_stock')->insert(['pool' => 'browser-test', 'number' => 'TEST-001']);
                $rules = [
                    'default' => ['authority' => $policy['authority'], 'fees' => ['treasury' => ['outcome' => 'fixed', 'minor' => 500]]],
                    'categories' => ['manufacturing' => []],
                    'skus' => ['MAYOR-MANUFACTURER-1' => ['category' => 'manufacturing']],
                ];
                $revision = $app->make(CommissioningRulePublication::class)
                    ->publish('browser-test', json_encode($rules, JSON_THROW_ON_ERROR), 1);
            }
            header('Content-Type: application/json');
            echo json_encode(['revision' => (int) $revision], JSON_THROW_ON_ERROR);

            return true;
        }
        if ($path === '/__development_result' && $_SERVER['REQUEST_METHOD'] === 'GET') {
            $payment = $db::table('business_permit_payment_requests')->first();
            $pin = $db::table('permit_application_rule_pins')->first();
            $run = $db::table('permit_workflow_runs')->first();
            $published = $db::table('permit_workflow_definitions')->whereNotNull('published_at')->find($run?->definition_id);
            header('Content-Type: application/json');
            echo json_encode([
                'amount' => (int) ($payment?->provider_collected_minor ?? 0),
                'status' => $payment?->status,
                'actor' => $db::table('permit_system_authorizations')->value('actor'),
                'revision' => (int) ($pin?->revision_id ?? 0),
                'activation' => (int) ($pin?->pilot_activation_id ?? 0),
                'definition' => (int) ($run?->definition_id ?? 0),
                'definitionHash' => $run?->definition_hash,
                'publishedYaml' => $published?->definition,
                'workflowCompleted' => $run?->completed_at !== null,
                'receipt' => $db::table('business_permit_receipts')->value('receipt_number'),
            ], JSON_THROW_ON_ERROR);

            return true;
        }
    }
    if ($path === '/__instant_tick' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        Artisan::call('permits:reconcile-instant');
        header('Content-Type: application/json');
        echo json_encode([
            'payments' => $db::table('business_permit_payment_requests')->count(),
            'receipts' => $db::table('business_permit_receipts')->count(),
            'permits' => $db::table('business_permit_issuances')->count(),
            'allocations' => $db::table('permit_receipt_stock')->whereNotNull('receipt_id')->count(),
        ], JSON_THROW_ON_ERROR);

        return true;
    }
}
if ($profile === false || $profile === '' || in_array($profile, ['staff', 'staff-signed', 'blank-store', 'riverglen', 'operator-handoff', 'measured-fees', 'paired-measured-fees'], true)) {
    config([
        'permit-workflow.instant' => [], 'permit-workflow.rule_revision_id' => null,
        'permit-workflow.rule_office_definition_id' => null, 'permit-workflow.staff_definition_id' => null,
    ]);
    if ($_SERVER['REQUEST_METHOD'] === 'GET' && preg_match('#^/__staff_state/([1-9][0-9]*)$#D', $path, $match)) {
        $id = (int) $match[1];
        $workflow = DB::table('permit_workflow_runs as runs')
            ->join('permit_workflow_definitions as definitions', 'definitions.id', '=', 'runs.definition_id')
            ->leftJoin('business_permit_assessments as assessments', 'assessments.application_id', '=', 'runs.application_id')
            ->leftJoin('business_permit_payment_requests as payments', 'payments.assessment_id', '=', 'assessments.id')
            ->leftJoin('business_permit_collections as collections', 'collections.payment_id', '=', 'payments.id')
            ->leftJoin('business_permit_receipts as receipts', 'receipts.collection_id', '=', 'collections.id')
            ->leftJoin('business_permit_authorizations as authorizations', 'authorizations.application_id', '=', 'runs.application_id')
            ->where('runs.application_id', $id)->whereNotNull('definitions.published_at')
            ->first([
                'runs.definition_id', 'runs.definition_hash', 'runs.completed_at', 'definitions.definition',
                'assessments.prepared_by', 'assessments.verified_by', 'assessments.approved_by',
                'payments.provider_collected_minor', 'receipts.receipt_number', 'authorizations.released_at',
            ]);
        $tasks = DB::table('permit_workflow_tasks')->where('application_id', $id)
            ->whereNotNull('completed_at')->orderBy('sequence')->pluck('step');
        header('Content-Type: application/json');
        $documents = collect(json_decode(DB::table('permit_declarations')->where('application_id', $id)
            ->latest('id')->value('declaration') ?? '{}', true)['supporting_documents'] ?? [])
            ->map(fn (array $document) => $document['sha256']);
        echo json_encode(compact('workflow', 'tasks', 'documents'), JSON_THROW_ON_ERROR);

        return true;
    }
}
$app->handleRequest(Request::capture());
