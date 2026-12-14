<?php

use App\Domain\BusinessPermits\ApplicationStatus;
use App\Domain\BusinessPermits\ApplicationWorkflow;
use App\Domain\BusinessPermits\AssessmentWorkflow;
use App\Domain\BusinessPermits\BusinessPermitApplication;
use App\Domain\BusinessPermits\CommissioningRulePublication;
use App\Domain\BusinessPermits\OfficeCoordination;
use App\Domain\BusinessPermits\PaymentWorkflow;
use App\Domain\BusinessPermits\PermitRulePin;
use App\Domain\BusinessPermits\PermitSystemActor;
use App\Domain\BusinessPermits\WorkflowDefinitionRepository;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;
use Webkul\Customer\Models\Customer;
use Webkul\User\Models\Admin;

uses(TestCase::class);

test('commissioned assessments preserve exact fees and office outcomes across rule publication', function () {
    Http::preventStrayRequests();
    $municipality = 'assessment-'.Str::lower((string) Str::ulid());
    [$preparer, $verifier, $approver] = Admin::factory()->count(3)->create()->all();
    $customer = Customer::factory()->create();
    $engineering = DB::table('permit_offices')->insertGetId(['municipality_key' => $municipality, 'code' => 'engineering', 'name' => 'Engineering']);
    DB::table('permit_offices')->insert(['municipality_key' => $municipality, 'code' => 'treasury', 'name' => 'Treasury']);
    DB::table('permit_office_memberships')->insert(['office_id' => $engineering, 'admin_id' => $approver->id]);

    $definitions = app(WorkflowDefinitionRepository::class);
    $instantDefinition = $definitions->storeDraft($municipality, file_get_contents(app_path('Domain/BusinessPermits/Definitions/instant-permit.v2.yaml')), $preparer->id);
    $definitions->publish($instantDefinition, $preparer->id);
    $officeDefinition = $definitions->storeDraft($municipality, file_get_contents(app_path('Domain/BusinessPermits/Definitions/office-permit.v1.yaml')), $preparer->id);
    $definitions->publish($officeDefinition, $preparer->id);

    $ordinarySku = 'MAYOR-MANUFACTURER-1';
    $exceptionSku = 'MAYOR-MANUFACTURER-2';
    $authority = 'Synthetic assessment approval';
    $rules = config('permit-rule-preview');
    $rules['default']['authority'] = $authority;
    $rules['default']['fees']['treasury']['minor'] = 505;
    $rules['skus'][$exceptionSku]['fees']['treasury'] = ['outcome' => 'fixed', 'minor' => 750];
    $publication = app(CommissioningRulePublication::class);
    $revision = $publication->publish($municipality, json_encode($rules, JSON_THROW_ON_ERROR), $preparer->id);

    $policy = [
        'definition_id' => $instantDefinition, 'system_actor' => PermitSystemActor::KEY,
        'authority' => $authority, 'municipality' => 'Test Municipality', 'signatory_name' => 'Test Mayor',
        'signatory_title' => 'Mayor', 'heading' => 'Test Permit', 'statement' => 'Synthetic document',
        'receipt_heading' => 'Test Receipt', 'pool' => $municipality, 'permit_prefix' => 'TEST-ASSESS', 'valid_days' => 30,
    ];
    DB::table('permit_receipt_stock')->insert(['pool' => $municipality, 'number' => strtoupper($municipality)]);
    config([
        'permit-workflow.rule_revision_id' => $revision,
        'permit-workflow.rule_office_definition_id' => $officeDefinition,
        'permit-workflow.instant' => [$ordinarySku => $policy + ['amount' => '5.05'], $exceptionSku => $policy + ['amount' => '7.50']],
    ]);

    $submit = function (string $sku, array $answers) use ($customer): BusinessPermitApplication {
        $application = BusinessPermitApplication::factory()->create([
            'customer_id' => $customer->id, 'fee_sku' => $sku, 'fee_name' => 'Manufacturing '.$sku,
        ]);
        $this->actingAs($customer, 'customer')->post(route('business-permits.submit', $application), $answers)
            ->assertSessionHasNoErrors()->assertRedirect();

        return $application;
    };
    $assertAssessment = function (int $applicationId, string $amount, string $source, int $minor): void {
        $assessment = DB::table('business_permit_assessments')->where('application_id', $applicationId)->sole();
        $lines = DB::table('business_permit_assessment_lines')->where('assessment_id', $assessment->id);
        expect($lines->pluck('amount', 'source_reference')->all())->toBe([$source => $amount])
            ->and($assessment->submitted_total)->toBe($amount);
        app(AssessmentWorkflow::class)->assertApprovedSnapshot($assessment);
        $payment = DB::table('business_permit_payment_requests')->where('assessment_id', $assessment->id)->sole();
        expect($payment->amount_minor)->toBe($minor)->and($payment->assessment_hash)->toBe($assessment->approved_hash);
    };

    $ordinary = $submit($ordinarySku, []);
    $unchanged = $submit($exceptionSku, ['premises_altered' => 'no']);
    $altered = $submit($exceptionSku, ['premises_altered' => 'yes']);
    $pins = app(PermitRulePin::class);
    expect($pins->find($ordinary->id)['fees']['treasury'])->toBe(['outcome' => 'fixed', 'minor' => 505, 'source' => 'Municipality'])
        ->and($pins->find($unchanged->id)['fees']['treasury'])->toBe(['outcome' => 'fixed', 'minor' => 750, 'source' => 'SKU: MAYOR-MANUFACTURER-2'])
        ->and($pins->find($ordinary->id)['tasks'])->toBe([])
        ->and($pins->find($unchanged->id)['tasks'])->toBe([])
        ->and($pins->find($altered->id)['tasks'])->toBe([
            ['office' => 'engineering', 'action' => 'Site visit', 'source' => 'SKU: MAYOR-MANUFACTURER-2'],
        ])
        ->and($pins->find($altered->id)['fees']['engineering'])->toBe(['outcome' => 'no_charge', 'source' => 'Category: manufacturing']);
    expect(DB::table('permit_office_routings')->whereIn('application_id', [$ordinary->id, $unchanged->id])->exists())->toBeFalse();
    $assertAssessment($ordinary->id, '5.05', $authority, 505);
    $assertAssessment($unchanged->id, '7.50', $authority, 750);

    $applications = app(ApplicationWorkflow::class);
    $applications->review($altered->id, ApplicationStatus::UnderReview, $preparer->id, $preparer->name, null);
    $applications->review($altered->id, ApplicationStatus::Reviewed, $preparer->id, $preparer->name, null);
    $routing = DB::table('permit_office_routings')->where('application_id', $altered->id)->sole();
    $work = DB::table('permit_office_work')->where('routing_id', $routing->id);
    expect($work->sole()->office_id)->toBe($engineering)->and($work->sole()->ordered_at)->toBeNull();
    $assessments = app(AssessmentWorkflow::class);
    expect(fn () => $assessments->start($altered->id, $preparer->id, $preparer->name))
        ->toThrow(ValidationException::class, 'Complete the previous workflow tasks');
    expect(DB::table('business_permit_assessments')->where('application_id', $altered->id)->exists())->toBeFalse();

    $rules['default']['fees']['treasury']['minor'] = 625;
    $rules['skus'][$exceptionSku]['fees']['treasury']['minor'] = 850;
    $replacement = $publication->publish($municipality, json_encode($rules, JSON_THROW_ON_ERROR), $preparer->id);
    config([
        'permit-workflow.rule_revision_id' => $replacement,
        'permit-workflow.instant' => [$ordinarySku => $policy + ['amount' => '6.25'], $exceptionSku => $policy + ['amount' => '8.50']],
    ]);
    $new = $submit($ordinarySku, []);
    expect($replacement)->not->toBe($revision)->and($pins->find($new->id)['revision_id'])->toBe($replacement);
    $assertAssessment($new->id, '6.25', $authority, 625);

    app(OfficeCoordination::class)->order($altered->id, $engineering, $approver->id, '0.00', 'Site visit completed without charge');
    expect($work->sole()->amount)->toBe('0.00');
    $assessmentId = $assessments->start($altered->id, $preparer->id, $preparer->name);
    $assessments->submit($assessmentId, $preparer->id, $preparer->name);
    $assessments->verify($assessmentId, $verifier->id, $verifier->name);
    $assessments->approve($assessmentId, $approver->id, $approver->name);
    app(PaymentWorkflow::class)->prepare($assessmentId, $preparer->id);

    foreach ([$ordinary, $unchanged, $altered] as $earlier) {
        expect($pins->find($earlier->id)['revision_id'])->toBe($revision);
    }
    $assertAssessment($ordinary->id, '5.05', $authority, 505);
    $assertAssessment($unchanged->id, '7.50', $authority, 750);
    $assertAssessment($altered->id, '7.50', 'Commissioned rule #'.$revision.' / treasury', 750);
    Http::assertNothingSent();
});
