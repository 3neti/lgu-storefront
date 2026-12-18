<?php

namespace App\Console\Commands;

use App\Domain\BusinessPermits\ApplicationStatus;
use App\Domain\BusinessPermits\ApplicationWorkflow;
use App\Domain\BusinessPermits\ApplicationWorkflowDefinition;
use App\Domain\BusinessPermits\AssessmentWorkflow;
use App\Domain\BusinessPermits\BuildingPermits;
use App\Domain\BusinessPermits\BusinessPermitApplication;
use App\Domain\BusinessPermits\CommissioningRulePublication;
use App\Domain\BusinessPermits\InstantCheckout;
use App\Domain\BusinessPermits\IpilPermitMailMerge;
use App\Domain\BusinessPermits\LocalPermitSimulation;
use App\Domain\BusinessPermits\OfficeCoordination;
use App\Domain\BusinessPermits\PaymentWorkflow;
use App\Domain\BusinessPermits\PermitDocument;
use App\Domain\BusinessPermits\PermitIssuanceWorkflow;
use App\Domain\BusinessPermits\PermitOrderWorkflow;
use App\Domain\BusinessPermits\PermitPdfTemplates;
use App\Domain\BusinessPermits\PermitReleaseWorkflow;
use App\Domain\BusinessPermits\PermitRulePin;
use App\Domain\BusinessPermits\PermitSystemActor;
use App\Domain\BusinessPermits\PublicPermitVerification;
use App\Domain\BusinessPermits\ReceiptDocument;
use App\Domain\BusinessPermits\TreasuryWorkflow;
use App\Domain\BusinessPermits\WorkflowDefinitionRepository;
use App\Domain\BusinessPermits\XChangePartnerClient;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Console\Command;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;
use Webkul\Product\Models\Product;

class PermitLifecycleScenario extends Command
{
    protected $signature = 'permits:scenario {--office} {--building} {--instant} {--self-service} {--commissioned} {--receipt-groups : Allocate and verify two official receipt groups} {--merged-template : Verify the merged Ipil template and scan its verification QR}';

    protected $description = 'Run a synthetic permit lifecycle through release and roll back all records';

    public function handle(ApplicationWorkflow $applications, AssessmentWorkflow $assessments, ApplicationWorkflowDefinition $definitions, PaymentWorkflow $payments, TreasuryWorkflow $treasury, PermitReleaseWorkflow $permits, PermitDocument $documents, PermitIssuanceWorkflow $issuances, PublicPermitVerification $verification): int
    {
        if (! app()->environment(['local', 'testing'])) {
            $this->error('This scenario is restricted to local and testing environments.');

            return self::FAILURE;
        }

        $building = (bool) $this->option('building');
        if ($building && (! app(BuildingPermits::class)->developmentEnabled() || $this->option('office')
            || $this->option('commissioned') || $this->option('instant') || $this->option('self-service')
            || $this->option('receipt-groups') || $this->option('merged-template'))) {
            $this->error('Run --building by itself with the live pilot inactive.');

            return self::FAILURE;
        }
        $grouped = (bool) $this->option('receipt-groups');
        $pdfText = $grouped ? (new ExecutableFinder)->find('pdftotext') : null;
        if ($grouped && (! $pdfText || $this->option('instant') || $this->option('self-service') || $this->option('commissioned'))) {
            $this->error('Receipt-group verification requires pdftotext and a staff-reviewed or office scenario.');

            return self::FAILURE;
        }

        $mergedTemplate = (bool) $this->option('merged-template');
        $rasterizer = $mergedTemplate ? (new ExecutableFinder)->find('pdftoppm') : null;
        $scanner = $mergedTemplate ? (new ExecutableFinder)->find('zbarimg') : null;
        if ($mergedTemplate && (! $grouped || ! $rasterizer || ! $scanner)) {
            $this->error('The merged template check requires --receipt-groups, pdftoppm, and zbarimg.');

            return self::FAILURE;
        }

        $previousDefinition = config('permit-workflow.staff_definition_id');
        $previousInstant = config('permit-workflow.instant');
        $previousRules = [
            'permit-workflow.rule_revision_id' => config('permit-workflow.rule_revision_id'),
            'permit-workflow.rule_office_definition_id' => config('permit-workflow.rule_office_definition_id'),
        ];
        $commissioned = (bool) $this->option('commissioned');
        DB::beginTransaction();
        try {
            $definitions->load(ApplicationWorkflowDefinition::CURRENT_VERSION);
            $token = Str::uuid()->toString();
            $customerId = DB::table('customers')->insertGetId(['first_name' => 'Scenario', 'last_name' => 'Applicant', 'email' => 'scenario-'.$token.'@example.test', 'status' => 1, 'is_verified' => 1, 'created_at' => now(), 'updated_at' => now()]);
            $system = (bool) $this->option('self-service');
            $adminCount = DB::table('admins')->count();
            $roleId = DB::table('roles')->insertGetId(['name' => 'Scenario '.$token, 'permission_type' => 'custom', 'permissions' => json_encode(['business-permits', 'permit-assessments', 'permit-assessments.verify', 'permit-assessments.approve'], JSON_THROW_ON_ERROR), 'created_at' => now(), 'updated_at' => now()]);
            $staffId = DB::table('admins')->insertGetId(['name' => 'Scenario Reviewer', 'email' => 'scenario-staff-'.$token.'@example.test', 'role_id' => $roleId, 'status' => 1, 'created_at' => now(), 'updated_at' => now()]);
            $verifierId = $system ? PermitSystemActor::ID : DB::table('admins')->insertGetId(['name' => 'Scenario Verifier', 'email' => 'scenario-verifier-'.$token.'@example.test', 'role_id' => $roleId, 'status' => 1, 'created_at' => now(), 'updated_at' => now()]);
            $approverId = $system ? PermitSystemActor::ID : DB::table('admins')->insertGetId(['name' => 'Scenario Approver', 'email' => 'scenario-approver-'.$token.'@example.test', 'role_id' => $roleId, 'status' => 1, 'created_at' => now(), 'updated_at' => now()]);
            $applicationId = $building ? null : DB::table('business_permit_applications')->insertGetId([
                'customer_id' => $customerId, 'fee_sku' => 'SCENARIO', 'fee_name' => 'Synthetic classification', 'business_name' => 'Scenario Business',
                'owner_name' => 'Scenario Applicant', 'business_address' => 'Synthetic address', 'nature_of_business' => 'Example', 'contact_number' => '0000',
                'status' => 'draft', 'workflow_version' => ApplicationWorkflowDefinition::CURRENT_VERSION,
                'workflow_definition_hash' => $definitions->hash(ApplicationWorkflowDefinition::CURRENT_VERSION), 'created_at' => now(), 'updated_at' => now(),
            ]);
            $repository = app(WorkflowDefinitionRepository::class);
            $municipalityKey = 'scenario-'.$token;
            if ($this->option('instant') || $system) {
                $definitionId = $repository->storeDraft($municipalityKey, file_get_contents(app_path('Domain/BusinessPermits/Definitions/'.($system ? 'instant-permit.v2.yaml' : 'instant-permit.v1.yaml'))), $staffId);
                $repository->publish($definitionId, $staffId);
                if ($system) {
                    DB::table('admins')->where('id', $staffId)->delete();
                    DB::table('roles')->where('id', $roleId)->delete();
                }
                $actors = $system ? ['system_actor' => PermitSystemActor::KEY] : ['preparer' => $staffId, 'verifier' => $verifierId, 'approver' => $approverId];
                $this->instant($applicationId, $customerId, $definitionId, $actors, $token);
                if ($system) {
                    $grant = DB::table('permit_system_authorizations')->where('application_id', $applicationId)->first();
                    $assessment = DB::table('business_permit_assessments')->where('application_id', $applicationId)->first();
                    if (! $grant || $grant->actor !== PermitSystemActor::KEY || (int) $assessment->approved_by !== PermitSystemActor::ID
                        || DB::table('admins')->count() !== $adminCount
                        || ! DB::table('business_permit_application_events')->where('application_id', $applicationId)->where('actor_type', 'system')->exists()) {
                        throw new RuntimeException('Self-service did not preserve system authority without staff accounts.');
                    }
                    $this->info('PASS: The authorized system actor assessed, reconciled, and issued without any staff account assigned to the transaction.');
                }

                return self::SUCCESS;
            }
            $officeProfile = $building || $commissioned || $this->option('office');
            $profile = $officeProfile ? 'office-permit' : 'staff-permit';
            $definitionId = $repository->storeDraft($municipalityKey, file_get_contents(app_path('Domain/BusinessPermits/Definitions/'.$profile.'.v1.yaml')), $staffId);
            $repository->publish($definitionId, $staffId);
            config(['permit-workflow.staff_definition_id' => $definitionId]);
            if ($commissioned) {
                $rules = config('permit-rule-preview');
                $rules['default']['authority'] = 'TEST AUTHORITY';
                $rules['default']['fees']['treasury']['minor'] = 30030;
                $engineering = DB::table('permit_offices')->insertGetId(['municipality_key' => $municipalityKey, 'code' => 'engineering', 'name' => 'Engineering']);
                DB::table('permit_offices')->insert(['municipality_key' => $municipalityKey, 'code' => 'treasury', 'name' => 'Treasury']);
                DB::table('permit_office_memberships')->insert(['office_id' => $engineering, 'admin_id' => $approverId]);
                $revision = app(CommissioningRulePublication::class)
                    ->publish($municipalityKey, json_encode($rules, JSON_THROW_ON_ERROR), $staffId);
                config(['permit-workflow.rule_revision_id' => $revision, 'permit-workflow.rule_office_definition_id' => $definitionId]);
                $instantDefinition = $repository->storeDraft($municipalityKey, file_get_contents(app_path('Domain/BusinessPermits/Definitions/instant-permit.v2.yaml')), $staffId);
                $repository->publish($instantDefinition, $staffId);
                $ordinary = (array) DB::table('business_permit_applications')->find($applicationId);
                unset($ordinary['id']);
                $ordinary['fee_sku'] = 'MAYOR-MANUFACTURER-1';
                $ordinaryId = DB::table('business_permit_applications')->insertGetId($ordinary);
                $this->instant($ordinaryId, $customerId, $instantDefinition, ['system_actor' => PermitSystemActor::KEY], $token);
                if (DB::table('permit_office_routings')->where('application_id', $ordinaryId)->exists()
                    || (int) DB::table('permit_application_rule_pins')->where('application_id', $ordinaryId)->value('revision_id') !== $revision) {
                    throw new RuntimeException('The ordinary SKU must pin the revision without opening office work.');
                }
                DB::table('business_permit_applications')->where('id', $applicationId)->update(['fee_sku' => 'MAYOR-MANUFACTURER-2']);
                app(PermitRulePin::class)->pin(BusinessPermitApplication::findOrFail($applicationId), true);
                config(['permit-workflow.rule_revision_id' => null]);
                $this->info('PASS: The ordinary commissioned SKU completed checkout without office work.');
            }
            if ($building) {
                $buildingPermits = app(BuildingPermits::class);
                $engineering = DB::table('permit_offices')->insertGetId(['municipality_key' => $municipalityKey, 'code' => 'engineering', 'name' => 'Engineering']);
                DB::table('permit_office_memberships')->insert(['office_id' => $engineering, 'admin_id' => $approverId]);
                if (! Product::where('sku', BuildingPermits::SKU)->exists()) {
                    Product::factory()->virtual()->create(['sku' => BuildingPermits::SKU]);
                }
                $revision = $buildingPermits->commission($definitionId, 30030, $staffId);
                $details = ['business_name' => 'Scenario Business', 'owner_name' => 'Scenario Applicant', 'business_address' => 'Synthetic address',
                    'nature_of_business' => 'One-storey development extension', 'contact_number' => '0000'];
                $sitePlan = Pdf::loadHTML('<h1>Synthetic site plan</h1>')->output();
                $proof = Pdf::loadHTML('<h1>Synthetic proof of site authority</h1>')->output();
                try {
                    $buildingPermits->submit($customerId, 'Scenario Applicant', $details, ['site_plan' => $sitePlan]);
                    throw new RuntimeException('Building intake accepted a missing required document.');
                } catch (ValidationException) {
                    if (DB::table('business_permit_applications')->where('customer_id', $customerId)->exists()) {
                        throw new RuntimeException('Incomplete Building Permit intake created an application.');
                    }
                }
                $applicationId = $buildingPermits->submit($customerId, 'Scenario Applicant', $details, ['site_plan' => $sitePlan, 'proof_of_site_authority' => $proof])->id;
                $nextRevision = $buildingPermits->commission($definitionId, 35030, $staffId);
                if ($nextRevision === $revision || $buildingPermits->document($applicationId, 'site_plan') !== $sitePlan
                    || $buildingPermits->document($applicationId, 'proof_of_site_authority') !== $proof) {
                    throw new RuntimeException('Building Permit documents or revision did not freeze.');
                }
                $this->info('PASS: Building Permit commissioning, required PDFs and immutable submission.');
            } else {
                $applications->submit($applicationId, $customerId, 'Scenario Applicant');
                $applications->review($applicationId, ApplicationStatus::UnderReview, $staffId, 'Scenario Reviewer', null);
                $applications->review($applicationId, ApplicationStatus::ChangesRequested, $staffId, 'Scenario Reviewer', 'Update the business address.');
                $applications->saveDraft($applicationId, $customerId, ['business_address' => 'Corrected synthetic address']);
                $applications->submit($applicationId, $customerId, 'Scenario Applicant');
                $applications->review($applicationId, ApplicationStatus::UnderReview, $staffId, 'Scenario Reviewer', null);
                $applications->review($applicationId, ApplicationStatus::Reviewed, $staffId, 'Scenario Reviewer', null);
            }
            if ($building) {
                $applications->review($applicationId, ApplicationStatus::UnderReview, $staffId, 'Scenario Reviewer', null);
                $applications->review($applicationId, ApplicationStatus::Reviewed, $staffId, 'Scenario Reviewer', null);
            }
            if (BusinessPermitApplication::findOrFail($applicationId)->status !== ApplicationStatus::Reviewed) {
                throw new RuntimeException('Application did not reach review complete.');
            }
            $events = DB::table('business_permit_application_events')->where('application_id', $applicationId)->orderBy('id')->get();
            $expectedEvents = $building ? ['submitted', 'under_review', 'reviewed'] : ['submitted', 'under_review', 'changes_requested', 'submitted', 'under_review', 'reviewed'];
            if ($events->pluck('to_status')->all() !== $expectedEvents || $events->contains(fn ($event) => $event->workflow_version !== ApplicationWorkflowDefinition::CURRENT_VERSION || $event->workflow_definition_hash !== $definitions->hash(ApplicationWorkflowDefinition::CURRENT_VERSION))) {
                throw new RuntimeException('Workflow definition version or transition history does not match the scenario.');
            }
            $this->info($building ? 'PASS: Building intake entered the versioned staff review.' : 'PASS: Versioned application workflow, corrections and transition history.');
            if ($commissioned || $building) {
                $coordination = app(OfficeCoordination::class);
                $officeIds = ['engineering' => $engineering];
                $routing = DB::table('permit_office_routings')->where('application_id', $applicationId)->first();
                $work = DB::table('permit_office_work')->where('routing_id', $routing->id)->get();
                if ($work->count() !== 1 || (int) $work->sole()->office_id !== $engineering
                    || (int) DB::table('permit_application_rule_pins')->where('application_id', $applicationId)->value('revision_id') !== $revision) {
                    throw new RuntimeException('The altered premises must route once to Engineering using the pinned revision.');
                }
                try {
                    $coordination->order($applicationId, $engineering, $verifierId, '0.00', 'Wrong office');
                    throw new RuntimeException('Unassigned actor completed the site visit.');
                } catch (HttpException $exception) {
                    if ($exception->getStatusCode() !== 403) {
                        throw $exception;
                    }
                }
                try {
                    $assessments->start($applicationId, $staffId, 'Scenario Reviewer');
                    throw new RuntimeException('Assessment started before the site visit.');
                } catch (ValidationException) {
                    $coordination->order($applicationId, $engineering, $approverId, '0.00', 'Synthetic site visit completed');
                }
                $this->info('PASS: Engineering received the pinned task and held assessment until the assigned officer acted.');
            } elseif ($officeProfile) {
                $coordination = app(OfficeCoordination::class);
                $officeIds = [];
                foreach (['bplo' => $staffId, 'health' => $verifierId, 'engineering' => $approverId] as $code => $adminId) {
                    $officeIds[$code] = DB::table('permit_offices')->insertGetId(['municipality_key' => $municipalityKey, 'code' => $code, 'name' => ucfirst($code)]);
                    DB::table('permit_office_memberships')->insert(['office_id' => $officeIds[$code], 'admin_id' => $adminId]);
                }
                $coordination->route($applicationId, $staffId, 'Synthetic routing', [
                    $officeIds['health'] => 'Check applicable fees', $officeIds['engineering'] => 'Check site',
                ]);
                try {
                    $coordination->order($applicationId, $officeIds['health'], $approverId, '100.10', 'Wrong office');
                    throw new RuntimeException('A wrong-office actor recorded an order.');
                } catch (HttpException $exception) {
                    if ($exception->getStatusCode() !== 403) {
                        throw $exception;
                    }
                }
                $coordination->order($applicationId, $officeIds['health'], $verifierId, '100.10', 'Synthetic fee');
                try {
                    $assessments->start($applicationId, $staffId, 'Scenario Reviewer');
                    throw new RuntimeException('Assessment started before all offices responded.');
                } catch (ValidationException) {
                    $coordination->order($applicationId, $officeIds['engineering'], $approverId, '0.00', 'No charge applies');
                }
            }
            $assessmentId = $assessments->start($applicationId, $staffId, 'Scenario Reviewer');
            if (! $officeProfile) {
                $assessments->addLine($assessmentId, ['description' => 'Synthetic charge A', 'amount' => '100.10', 'source_reference' => 'Synthetic reference'], $staffId, 'Scenario Reviewer');
            }
            if (! $commissioned && ! $building) {
                $assessments->addLine($assessmentId, ['description' => 'Synthetic charge B', 'amount' => '200.20', 'source_reference' => 'Synthetic reference'], $staffId, 'Scenario Reviewer');
            }
            if ($grouped) {
                $line = DB::table('business_permit_assessment_lines')->where('assessment_id', $assessmentId)->orderBy('id')->value('id');
                $assessments->assignReceiptGroup($assessmentId, $line, $officeProfile ? 'health' : 'municipal-fees', $staffId, 'Scenario Reviewer');
            }
            $assessments->submit($assessmentId, $staffId, 'Scenario Reviewer');
            $assessment = DB::table('business_permit_assessments')->find($assessmentId);
            if ($assessment->status !== 'submitted' || $assessment->submitted_total !== '300.30') {
                throw new RuntimeException('Assessment snapshot did not match the scenario.');
            }
            try {
                $assessments->addLine($assessmentId, ['description' => 'Late charge', 'amount' => '1.00', 'source_reference' => 'Synthetic'], $staffId, 'Scenario Reviewer');
                throw new RuntimeException('Submitted assessment accepted a late line.');
            } catch (ValidationException) {
                $this->info('PASS: Review, assessment, exact total and locked snapshot.');
            }

            $assessments->verify($assessmentId, $verifierId, 'Scenario Verifier');
            $assessments->approve($assessmentId, $approverId, 'Scenario Approver');
            $approved = DB::table('business_permit_assessments')->find($assessmentId);
            if ($approved->status !== 'approved' || $approved->submitted_total !== '300.30' || $approved->snapshot_hash !== $approved->verified_hash || $approved->snapshot_hash !== $approved->approved_hash || $approved->verified_by !== $verifierId || $approved->approved_by !== $approverId) {
                throw new RuntimeException('Verification or approval does not match the frozen assessment.');
            }
            $this->info('PASS: Independent verification and approval of the same snapshot.');

            if ($building) {
                $payments = new PaymentWorkflow($assessments, new class extends LocalPermitSimulation
                {
                    public function enabled(): bool
                    {
                        return true;
                    }
                });
            }
            $paymentId = $payments->prepare($assessmentId, $staffId);
            $payment = DB::table('business_permit_payment_requests')->find($paymentId);
            if ($payment->status !== 'ready' || (int) $payment->amount_minor !== 30030 || $payment->assessment_hash !== $approved->approved_hash || $payments->prepare($assessmentId, $staffId) !== $paymentId) {
                throw new RuntimeException('Payment request does not match the approved assessment.');
            }
            $this->info('PASS: Exact approved payment request, without contacting a provider.');

            if ($building) {
                $payments->initiate($paymentId, $customerId);
                $attempt = DB::table('business_permit_payment_requests')->find($paymentId);
                if ($attempt->attempt_reference !== 'SIM-BUILDING-'.$paymentId || ! $attempt->qr_image) {
                    throw new RuntimeException('Building checkout failed to issue a simulated QR.');
                }
                $payments->check($paymentId, $customerId);
                $payments->reconcileForStaff($paymentId, $verifierId);
                $order = app(PermitOrderWorkflow::class)->existing($assessmentId, $approved->approved_hash);
                $invoice = $order?->invoices()->sole();
                if ($invoice?->state !== 'paid' || (int) round($invoice->grand_total * 100) !== 30030) {
                    throw new RuntimeException('Building Permit checkout did not produce a matching paid Bagisto invoice.');
                }
                $this->info('PASS: Simulated Building Permit QR and matching paid Bagisto invoice.');
            } else {
                $fakeProvider = new class extends XChangePartnerClient
                {
                    public bool $paid = false;

                    public function enabled(): bool
                    {
                        return true;
                    }

                    public function issue(object $payment, string $secret): string
                    {
                        return 'SCENARIO';
                    }

                    public function attempt(object $payment, string $code): array
                    {
                        return ['reference' => 'SCENARIO-ATTEMPT', 'expires_at' => now()->addMinutes(10)->toIso8601String(), 'image' => base64_encode('synthetic-not-a-qr')];
                    }

                    public function inquiry(object $payment, string $code): array
                    {
                        return ['target_amount_minor' => 30030, 'collected_total_minor' => $this->paid ? 30030 : 0, 'is_fully_collected' => $this->paid, 'is_terminal' => $this->paid];
                    }
                };
                $syntheticPayments = new PaymentWorkflow($assessments, $fakeProvider);
                $syntheticPayments->initiate($paymentId, $customerId);
                $syntheticPayments->check($paymentId, $customerId);
                $pending = DB::table('business_permit_payment_requests')->find($paymentId);
                if ($pending->status !== 'awaiting_payment' || (int) $pending->provider_collected_minor !== 0) {
                    throw new RuntimeException('An unpaid request did not remain pending.');
                }
                $fakeProvider->paid = true;
                $syntheticPayments->reconcileForStaff($paymentId, $verifierId);
                $syntheticPayments->reconcileForStaff($paymentId, $verifierId);
            }
            $reconciled = DB::table('business_permit_payment_requests')->find($paymentId);
            if ($reconciled->status !== 'provider_confirmed' || (int) $reconciled->provider_target_minor !== 30030 || (int) $reconciled->provider_collected_minor !== 30030 || ! $reconciled->provider_confirmed_at || $reconciled->qr_image !== null || DB::table('business_permit_payment_events')->where('payment_id', $paymentId)->where('action', 'provider_confirmed')->where('actor_type', $building ? 'customer' : 'admin')->where('actor_id', $building ? $customerId : $verifierId)->count() !== 1) {
                throw new RuntimeException('Synthetic provider confirmation did not complete.');
            }
            $this->info($building ? 'PASS: Exact simulated collection and idempotent reconciliation.' : 'PASS: Synthetic QR, pending payment and idempotent staff reconciliation; no treasury collection recorded.');

            $collectionId = $treasury->recordCollection($paymentId, $staffId, 'Scenario Reviewer');
            if ($treasury->recordCollection($paymentId, $staffId, 'Scenario Reviewer') !== $collectionId) {
                throw new RuntimeException('Treasury collection was duplicated.');
            }
            $today = now()->toDateString();
            $suffix = strtoupper(substr($token, 0, 8));
            $firstNumber = $mergedTemplate ? 'TEST-GEN-'.$suffix : '0000123';
            $secondNumber = $mergedTemplate ? 'TEST-OFFICE-'.$suffix : '0000124';
            $permitNumber = $mergedTemplate ? 'TEST-'.$suffix : 'SCENARIO-001';
            $receiptId = $treasury->recordReceipt($paymentId, $firstNumber, $today, $verifierId, 'Scenario Verifier');
            if ($treasury->recordReceipt($paymentId, $firstNumber, $today, $verifierId, 'Scenario Verifier') !== $receiptId) {
                throw new RuntimeException('Receipt was duplicated.');
            }
            if ($grouped) {
                $group = $officeProfile ? 'health' : 'municipal-fees';
                try {
                    $permits->authorize($applicationId, 'SCENARIO-AUTH', true, $approverId, 'Scenario Approver');
                    throw new RuntimeException('Partial official receipt coverage allowed authorization.');
                } catch (ValidationException $exception) {
                    if (! isset($exception->errors()['receipt'])) {
                        throw $exception;
                    }
                }
                try {
                    $treasury->recordReceipt($paymentId, $firstNumber, $today, $verifierId, 'Scenario Verifier', group: $group);
                    throw new RuntimeException('One OR number was reused across two groups.');
                } catch (ValidationException $exception) {
                    if (! isset($exception->errors()['receipt_number'])) {
                        throw $exception;
                    }
                }
                $secondId = $treasury->recordReceipt($paymentId, $secondNumber, $today, $verifierId, 'Scenario Verifier', group: $group);
                if ($treasury->recordReceipt($paymentId, $secondNumber, $today, $verifierId, 'Scenario Verifier', group: $group) !== $secondId
                    || (int) DB::table('business_permit_receipts')->where('id', $secondId)->value('amount_minor') !== 10010
                    || (int) DB::table('business_permit_receipts')->where('id', $receiptId)->value('amount_minor') !== 20020) {
                    throw new RuntimeException('Receipt groups did not reconcile or retry safely.');
                }
                $this->info('PASS: ₱300.30 collection split into ₱200.20 and ₱100.10 receipts; partial coverage blocks authorization.');
            }
            $collection = DB::table('business_permit_collections')->find($collectionId);
            $receipt = DB::table('business_permit_receipts')->find($receiptId);
            if ((int) $collection->amount_minor !== 30030 || $collection->assessment_hash !== $approved->approved_hash || $receipt->receipt_number !== $firstNumber || (int) $receipt->collection_id !== $collectionId || $receipt->recorded_by !== $verifierId) {
                throw new RuntimeException('Treasury collection or receipt does not match the scenario.');
            }
            $this->info('PASS: Treasury collection and manually numbered official receipt, with idempotent recording.');

            if ($officeProfile) {
                if (! $commissioned && ! $building) {
                    $coordination->certify($applicationId, $officeIds['health'], $verifierId, 'Health requirements met');
                }
                try {
                    $permits->authorize($applicationId, 'SCENARIO-AUTH', true, $approverId, 'Scenario Approver');
                    throw new RuntimeException('Authorization bypassed outstanding certification.');
                } catch (ValidationException) {
                    $coordination->certify($applicationId, $officeIds['engineering'], $approverId, 'Site requirements met');
                }
            }
            $authorizationId = $permits->authorize($applicationId, 'SCENARIO-AUTH', true, $approverId, 'Scenario Approver');
            if ($permits->authorize($applicationId, 'SCENARIO-AUTH', true, $approverId, 'Scenario Approver') !== $authorizationId) {
                throw new RuntimeException('Permit authorization was duplicated.');
            }
            if (! str_starts_with($documents->render($applicationId), '%PDF-')) {
                throw new RuntimeException('Permit preview did not render as a PDF.');
            }
            $templateId = null;
            if ($mergedTemplate) {
                $ipil = app(IpilPermitMailMerge::class);
                $templates = app(PermitPdfTemplates::class);
                $templateId = $templates->store('Scenario Ipil permit artwork', $ipil->artwork(), $approverId, $ipil->fieldMap());
                DB::table('permit_pdf_templates')->where('id', $templateId)->update(['published_at' => now(), 'published_by' => $approverId]);
                DB::table('permit_pdf_template_selection')->where('id', 1)->delete();
                $templates->select($templateId, $approverId);
            }
            $issuanceId = $issuances->issue($applicationId, ['permit_number' => $permitNumber, 'issued_on' => $today, 'valid_from' => $today, 'valid_until' => now()->addYear()->toDateString(), 'municipality' => 'Scenario Municipality', 'signatory_name' => 'Scenario Mayor', 'signatory_title' => 'Municipal Mayor', 'heading' => 'Business Permit', 'statement' => 'Scenario permit statement.', 'issue_confirmed' => true], $approverId, 'Scenario Approver');
            $issuance = DB::table('business_permit_issuances')->find($issuanceId);
            $issuedPdf = $documents->render($applicationId);
            $template = json_decode($issuance->template_snapshot, true, flags: JSON_THROW_ON_ERROR);
            $expectedTemplate = $mergedTemplate ? 'merged-permit-v1' : 'municipal-permit-v2';
            if (! str_starts_with($issuedPdf, '%PDF-') || $issuance->pdf_hash !== hash('sha256', $issuedPdf) || $issuance->signatory_name !== 'Scenario Mayor' || $issuance->issued_on !== $today || $issuance->valid_from !== $today || $template['version'] !== $expectedTemplate || ($mergedTemplate && (int) $template['admin_version_id'] !== $templateId)) {
                throw new RuntimeException('Permit issuance did not preserve document details.');
            }
            if ($building && ($template['heading'] !== 'Building Permit'
                || ! str_contains($template['statement'], 'Development specimen'))) {
                throw new RuntimeException('Building issuance used the wrong document identity.');
            }
            if ($grouped) {
                foreach ([$issuedPdf, app(ReceiptDocument::class)->render($applicationId)] as $pdf) {
                    $text = (new Process([$pdfText, '-', '-'], input: $pdf))->mustRun()->getOutput();
                    if (! str_contains($text, $firstNumber) || ! str_contains($text, $secondNumber)) {
                        throw new RuntimeException('A grouped official receipt number is missing from the PDF.');
                    }
                }
                $this->info('PASS: The permit and official receipt packet both print the two OR numbers.');
            }
            if ($verification->find($issuance->verification_reference) !== null) {
                throw new RuntimeException('An unreleased permit was publicly verifiable.');
            }
            $permits->release($applicationId, $permitNumber, 'Scenario Applicant', $verifierId, 'Scenario Verifier');
            $permits->release($applicationId, $permitNumber, 'Scenario Applicant', $verifierId, 'Scenario Verifier');
            $permit = DB::table('business_permit_authorizations')->find($authorizationId);
            if ((int) $permit->receipt_id !== $receiptId || $permit->permit_number !== $permitNumber || $permit->released_to !== 'Scenario Applicant' || (int) $permit->authorized_by !== $approverId || (int) $permit->released_by !== $verifierId || ! $permit->released_at) {
                throw new RuntimeException('Permit authorization or release did not match the scenario.');
            }
            $this->info('PASS: Receipt-backed authorization and idempotent permit release.');
            if ($documents->render($applicationId, true) !== $issuedPdf) {
                throw new RuntimeException('Released permit record did not render as a PDF.');
            }
            $this->info('PASS: Issued permit PDF, frozen template and release of the same document.');
            $public = $verification->find($issuance->verification_reference);
            if (! $public || $public['permit_number'] !== $permitNumber || $public['business_name'] !== 'Scenario Business' || $public['date_status'] !== 'within_dates' || $verification->find(str_repeat('0', 32)) !== null) {
                throw new RuntimeException('Public permit verification failed.');
            }
            $this->info('PASS: Released permit public verification with limited facts.');
            if ($mergedTemplate) {
                $png = (new Process([$rasterizer, '-f', '1', '-l', '1', '-r', '200', '-png', '-singlefile', '-'], input: $issuedPdf))->mustRun()->getOutput();
                $url = trim((new Process([$scanner, '--quiet', '--raw', '-'], input: $png))->mustRun()->getOutput());
                $expectedUrl = rtrim((string) config('app.url'), '/').route('permits.verify', ['reference' => $issuance->verification_reference], false);
                if ($url !== $expectedUrl) {
                    throw new RuntimeException('The scanned QR does not match the released permit verification URL.');
                }
                $response = app(HttpKernel::class)->handle(Request::create($url));
                if ($response->getStatusCode() !== 200 || ! str_contains($response->getContent(), $permitNumber)
                    || ! str_contains($response->getContent(), 'Within recorded dates')) {
                    throw new RuntimeException('The scanned verification URL did not show the released permit.');
                }
                $this->info('PASS: The selected Ipil template printed '.$firstNumber.' and '.$secondNumber.'.');
                $this->info('PASS: Scanned QR opened '.$url.' and displayed '.$permitNumber.' without sign-in.');
            }

            $run = DB::table('permit_workflow_runs')->where('application_id', $applicationId)->first();
            $tasks = DB::table('permit_workflow_tasks')->where('application_id', $applicationId)->orderBy('sequence')->get();
            $expected = ['changes_requested', 'resubmitted', 'approved', 'submitted', 'verified', 'approved', 'confirmed', 'recorded', 'recorded', 'authorized', 'issued', 'released'];
            if ($officeProfile) {
                array_splice($expected, 3, 0, ['routed', 'completed']);
                array_splice($expected, 11, 0, ['certified']);
            }
            if ($building) {
                $expected = array_slice($expected, 2);
            }
            if (! $run->completed_at || ($building && (int) app(PermitRulePin::class)->find($applicationId)['revision_id'] !== $revision) || (int) $run->definition_id !== $definitionId || $tasks->pluck('outcome')->all() !== $expected || $tasks->contains(fn ($task) => ! $task->evidence_id || ! $task->completed_at)) {
                throw new RuntimeException('The pinned workflow did not complete with the expected task evidence.');
            }
            $this->info('PASS: Published and pinned staff workflow completed with evidence for every task.');

            return self::SUCCESS;
        } finally {
            config(['permit-workflow.staff_definition_id' => $previousDefinition]);
            config(['permit-workflow.instant' => $previousInstant]);
            config($previousRules);
            DB::rollBack();
            $this->info('Scenario records rolled back.');
        }
    }

    private function instant(int $applicationId, int $customerId, int $definitionId, array $actors, string $token): void
    {
        $sku = DB::table('business_permit_applications')->where('id', $applicationId)->value('fee_sku');
        config(['permit-workflow.instant' => [$sku => [
            'definition_id' => $definitionId, 'amount' => '300.30', 'authority' => 'TEST AUTHORITY',
            'municipality' => 'Test Municipality', 'signatory_name' => 'Test Mayor', 'signatory_title' => 'Mayor',
            'heading' => 'TEST Permit', 'statement' => 'Synthetic scenario document', 'receipt_heading' => 'TEST Receipt',
            'pool' => $token, 'permit_prefix' => 'TEST-INSTANT', 'valid_days' => 30,
        ] + $actors]]);
        $stock = ['pool' => $token, 'number' => strtoupper('TEST-'.$token)];
        DB::table('permit_receipt_stock')->insert($stock);
        $fake = new class extends XChangePartnerClient
        {
            public bool $paid = false;

            public function enabled(): bool
            {
                return true;
            }

            public function issue(object $payment, string $secret): string
            {
                return 'INSTANT-SCENARIO';
            }

            public function attempt(object $payment, string $code): array
            {
                return ['reference' => 'TEST', 'expires_at' => now()->addMinutes(10)->toIso8601String(), 'image' => base64_encode('synthetic')];
            }

            public function inquiry(object $payment, string $code): array
            {
                return ['target_amount_minor' => 30030, 'collected_total_minor' => $this->paid ? 30030 : 0, 'is_fully_collected' => $this->paid, 'is_terminal' => $this->paid];
            }
        };
        $payments = new PaymentWorkflow(app(AssessmentWorkflow::class), $fake);
        $checkout = app()->makeWith(InstantCheckout::class, ['payments' => $payments]);
        $payment = $checkout->begin($applicationId, $customerId, 'Scenario Applicant');
        $payments->initiate($payment, $customerId);
        $checkout->process($applicationId);
        if (DB::table('permit_receipt_stock')->where('pool', $token)->whereNotNull('receipt_id')->exists()) {
            throw new RuntimeException('An unpaid checkout consumed receipt stock.');
        }
        $fake->paid = true;
        if (isset($actors['system_actor'])) {
            $grant = DB::table('permit_system_authorizations')->where('application_id', $applicationId);
            $hash = $grant->value('policy_hash');
            $grant->update(['policy_hash' => str_repeat('0', 64)]);
            try {
                $checkout->process($applicationId);
                throw new RuntimeException('A changed system authorization allowed fulfillment.');
            } catch (ValidationException $exception) {
                if (! isset($exception->errors()['system_actor'])) {
                    throw $exception;
                }
            }
            $grant->update(['policy_hash' => $hash]);
        }
        DB::table('permit_receipt_stock')->where('pool', $token)->delete();
        try {
            $checkout->process($applicationId);
            throw new RuntimeException('Checkout fulfilled without receipt stock.');
        } catch (ValidationException $exception) {
            if (($exception->errors()['instant'][0] ?? null) !== 'Official receipt stock is exhausted.') {
                throw $exception;
            }
        }
        DB::table('permit_receipt_stock')->insert($stock);
        $checkout->process($applicationId);
        $checkout->process($applicationId);
        if (! str_starts_with($checkout->receipt($applicationId), '%PDF-')
            || ! str_starts_with(app(PermitDocument::class)->render($applicationId, true), '%PDF-')
            || ! DB::table('permit_workflow_runs')->where('application_id', $applicationId)->whereNotNull('completed_at')->exists()
            || DB::table('permit_receipt_stock')->where('pool', $token)->whereNotNull('receipt_id')->count() !== 1) {
            throw new RuntimeException('Instant fulfillment did not release both documents with one stock allocation.');
        }
        $reference = DB::table('business_permit_issuances as issuances')
            ->join('business_permit_authorizations as authorizations', 'authorizations.id', '=', 'issuances.authorization_id')
            ->where('authorizations.application_id', $applicationId)->value('issuances.verification_reference');
        if (! $reference || ! app(PublicPermitVerification::class)->find($reference)) {
            throw new RuntimeException('The instant permit did not pass public verification.');
        }
        $this->info('PASS: Instant checkout, pending payment, stock exhaustion and recovery, idempotent fulfillment, both PDFs, and public verification.');
    }
}
