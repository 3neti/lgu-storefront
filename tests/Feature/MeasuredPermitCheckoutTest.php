<?php

use App\Domain\BusinessPermits\ApplicationStatus;
use App\Domain\BusinessPermits\ApplicationWorkflow;
use App\Domain\BusinessPermits\AssessmentWorkflow;
use App\Domain\BusinessPermits\BusinessPermitApplication;
use App\Domain\BusinessPermits\FixedBusinessFees;
use App\Domain\BusinessPermits\PaymentWorkflow;
use App\Domain\BusinessPermits\PermitFeePreviewDraft;
use App\Domain\BusinessPermits\PermitOrderWorkflow;
use App\Domain\BusinessPermits\PermitRulePin;
use App\Domain\BusinessPermits\PilotActivation;
use App\Domain\BusinessPermits\XChangePartnerClient;
use App\Http\Controllers\Domain\BusinessPermits\AssessmentController;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\Yaml\Yaml;
use Tests\TestCase;
use Webkul\Customer\Models\Customer;
use Webkul\Product\Models\Product;
use Webkul\User\Models\Admin;
use Webkul\User\Models\Role;

uses(TestCase::class);

dataset('signed area fee boundaries', [
    'Ipil lower band upper bound' => ['ipil-development', 'measured-permit-fees.yaml', '100.00', '0.00', 50, '1.00', '2.00', 500],
    'Ipil upper band lower bound' => ['ipil-development', 'measured-permit-fees.yaml', '100.01', '100.01', 50, '1.00', '3.00', 600],
    'Riverglen with the same signed inputs' => ['riverglen-development', 'riverglen-measured-permit-fees.yaml', '100.01', '100.01', 75, '1.50', '4.00', 750],
]);

test('signed measured fees stay frozen through QR Ph and the native invoice', function (string $municipality, string $fixture, string $area, string $band, int $employeeRate, string $employeeFee, string $areaFee, int $expected) {
    $sku = 'MAYOR-MANUFACTURER-1';
    $draft = Yaml::parseFile(__DIR__.'/../Fixtures/'.$fixture);
    $product = Product::firstOrCreate(['sku' => $sku], ['type' => 'virtual', 'attribute_family_id' => 1]);
    DB::table('product_flat')->updateOrInsert(['product_id' => $product->id, 'sku' => $sku], ['name' => 'Micro industry', 'status' => 1, 'visible_individually' => 1]);
    foreach (['TEST-MEASURED-BASE', 'TEST-MEASURED-OCCUPATION', 'TEST-MEASURED-AREA'] as $chargeSku) {
        Product::create(['sku' => $chargeSku, 'type' => 'virtual', 'attribute_family_id' => 1]);
    }
    $role = Role::factory()->create(['permission_type' => 'all']);
    [$preparer, $verifier, $approver] = Admin::factory()->count(3)->create(['role_id' => $role->id])->all();
    $revisions = app(FixedBusinessFees::class);
    DB::table('permit_offices')->insert(['municipality_key' => $municipality, 'code' => 'treasury', 'name' => 'Treasury']);
    $this->actingAs($preparer, 'admin');
    $this->post(route('admin.permit-commissioning.fees.calculate'), [
        'sample' => 'saved-fees', 'intent' => 'import', 'municipality' => $municipality,
        'draft_name' => 'Development measured draft', 'draft_yaml' => Yaml::dump($draft, 8),
    ])->assertOk();
    $saved = PermitFeePreviewDraft::where('name', 'Development measured draft')->sole();
    $reviewFee = route('admin.permit-commissioning.fixed-fees.review', $saved->id);
    $this->get($reviewFee)->assertOk()->assertSee('Select a published question revision')->assertDontSee('Publish measured-fee revision');
    expect(fn () => $revisions->publish($municipality, $draft, $preparer->id))
        ->toThrow(ValidationException::class, 'required non-negative employee count');

    $fields = ['required' => true, 'scope' => 'application', 'maximum' => null];
    $questions = json_encode([$sku => ['questions' => [
        'employee_count' => $fields + ['label' => 'Employee count', 'type' => 'integer', 'precision' => 0, 'units' => '', 'minimum' => '0'],
        'floor_area_m2' => $fields + ['label' => 'Floor area', 'type' => 'decimal', 'precision' => 2, 'units' => 'm²', 'minimum' => '0.01'],
    ]]], JSON_THROW_ON_ERROR);
    $questionRevision = DB::table('permit_question_revisions')->insertGetId([
        'name' => 'Development measurements', 'questions' => $questions, 'workbook_values' => '[]',
        'fingerprint' => hash('sha256', $questions), 'created_at' => now(), 'created_by' => $preparer->id,
        'published_at' => now(), 'published_by' => $preparer->id,
    ]);
    DB::table('permit_commissioning_settings')->updateOrInsert(['id' => 1], ['question_revision_id' => $questionRevision]);
    $feeReview = $this->get($reviewFee)->assertOk()->assertSee('Publish measured-fee revision')->assertSee('question revision #'.$questionRevision);
    $publishFee = route('admin.permit-commissioning.fixed-fees.publish', $saved->id);
    $differentQuestions = (array) DB::table('permit_question_revisions')->find($questionRevision);
    unset($differentQuestions['id']);
    $questionRevision = DB::table('permit_question_revisions')->insertGetId($differentQuestions);
    DB::table('permit_commissioning_settings')->where('id', 1)->update(['question_revision_id' => $questionRevision]);
    $this->from($reviewFee)->post($publishFee, ['token' => $feeReview->viewData('token')])->assertSessionHasErrors('fixed_fees');
    expect($revisions->published()->where('municipality_key', $municipality)->exists())->toBeFalse();
    $feeReview = $this->get($reviewFee)->assertOk()->assertSee('question revision #'.$questionRevision);
    $this->post($publishFee, ['token' => $feeReview->viewData('token')])
        ->assertSessionHasNoErrors()->assertRedirect();
    $revision = (int) $revisions->published()->where('municipality_key', $municipality)->value('id');
    $this->post(route('admin.permit-commissioning.fixed-fees.select'), ['revision' => $revision])
        ->assertSessionHasNoErrors()->assertRedirect();

    $bands = $draft['default']['components']['floor-area']['bands'];
    foreach (['100.00' => 'Floor-area bands overlap.', '100.02' => 'No fee band covers this floor area.'] as $invalidStart => $message) {
        $invalid = $draft;
        $invalid['default']['components']['floor-area']['bands'][1] = ['min' => $invalidStart] + $bands[1];
        expect(fn () => $revisions->review($invalid))->toThrow(ValidationException::class, $message);
    }

    $customer = Customer::factory()->create(['channel_id' => core()->getCurrentChannel()->id]);
    $application = BusinessPermitApplication::factory()->create([
        'customer_id' => $customer->id, 'status' => 'draft', 'fee_sku' => $sku,
        'question_revision_id' => $questionRevision,
        'question_answers' => ['employee_count' => '2', 'floor_area_m2' => $area],
    ]);
    $this->actingAs($customer, 'customer');
    $unsigned = BusinessPermitApplication::factory()->create([
        'customer_id' => $customer->id, 'status' => 'draft', 'fee_sku' => $sku,
    ]);
    $this->post(route('business-permits.submit', $unsigned))->assertSessionHasErrors(['employee_count', 'floor_area_m2']);
    $this->assertDatabaseMissing('permit_application_rule_pins', ['application_id' => $unsigned->id]);
    $review = $this->get(route('business-permits.review', $application))->assertOk();
    $image = imagecreatetruecolor(600, 200);
    imagefill($image, 0, 0, imagecolorallocate($image, 255, 255, 255));
    imageline($image, 10, 20, 200, 50, imagecolorallocate($image, 0, 0, 0));
    ob_start();
    imagepng($image);
    $this->post(route('business-permits.submit', $application), [
        'undertaking' => '1', 'review_token' => $review->viewData('reviewToken'),
        'signature' => 'data:image/png;base64,'.base64_encode(ob_get_clean()),
        'employee_count' => '99', 'floor_area_m2' => '999.99',
    ])->assertSessionHasNoErrors()->assertRedirect();

    $pin = app(PermitRulePin::class)->find($application->id);
    $evidence = $pin['measured_fee_evidence'];
    expect((int) $pin['revision_id'])->toBe($revision)
        ->and($evidence['inputs'])->toBe(['employee_count' => '2', 'floor_area_m2' => $area])
        ->and($evidence['question_revision_id'])->toBe($questionRevision)
        ->and($evidence['calculations']['component:occupation']['unit_minor'])->toBe($employeeRate)
        ->and($evidence['calculations']['component:floor-area']['band']['min'])->toBe($band)
        ->and(array_column($pin['fixed_business_lines'], 'amount'))->toBe(['2.00', $employeeFee, $areaFee]);

    $draft['default']['components']['occupation']['unit_minor'] = 99;
    $replacement = $revisions->publish($municipality, $draft, $preparer->id);
    $revisions->selectRevision($replacement);
    expect($replacement)->not->toBe($revision);

    $workflow = app(ApplicationWorkflow::class);
    $workflow->review($application->id, ApplicationStatus::UnderReview, $preparer->id, $preparer->name, null);
    $workflow->review($application->id, ApplicationStatus::Reviewed, $preparer->id, $preparer->name, null);
    $assessments = app(AssessmentWorkflow::class);
    $assessmentId = $assessments->start($application->id, $preparer->id, $preparer->name);
    $assessments->submit($assessmentId, $preparer->id, $preparer->name);
    $assessments->verify($assessmentId, $verifier->id, $verifier->name);
    $assessments->approve($assessmentId, $approver->id, $approver->name);
    $assessment = DB::table('business_permit_assessments')->find($assessmentId);
    $snapshot = json_decode($assessment->snapshot_data, true, flags: JSON_THROW_ON_ERROR);
    expect($snapshot['fixed_business_fees']['measured_fee_evidence'])->toBe($evidence)
        ->and($assessment->approved_hash)->toBe(hash('sha256', $assessment->snapshot_data))
        ->and((int) round((float) $snapshot['total'] * 100))->toBe($expected);
    expect(app(AssessmentController::class)->show($assessmentId)->getData()['measuredFees'])->toBe($evidence);

    $provider = new class extends XChangePartnerClient
    {
        public ?int $requested = null;

        public function enabled(): bool
        {
            return true;
        }

        public function issue(object $payment, string $secret): string
        {
            $this->requested = (int) $payment->amount_minor;

            return 'TEST-MEASURED-FEE';
        }

        public function attempt(object $payment, string $code): array
        {
            return ['reference' => $code, 'expires_at' => now()->addHour()->toIso8601String(), 'image' => base64_encode('test')];
        }

        public function inquiry(object $payment, string $code): array
        {
            return ['target_amount_minor' => (int) $payment->amount_minor, 'collected_total_minor' => (int) $payment->amount_minor,
                'is_fully_collected' => true, 'is_terminal' => true];
        }
    };
    app()->instance(XChangePartnerClient::class, $provider);
    $payments = app(PaymentWorkflow::class);
    $payment = $payments->prepare($assessmentId, $preparer->id);
    $this->post(route('business-permits.payment.initiate', $payment))->assertSessionHasNoErrors()
        ->assertRedirect(route('business-permits.payment.show', $payment));
    expect($provider->requested)->toBe($expected);
    $this->post(route('business-permits.payment.check', $payment))->assertSessionHasNoErrors();
    $this->post(route('business-permits.payment.check', $payment))->assertSessionHasNoErrors();
    $paymentRecord = DB::table('business_permit_payment_requests')->find($payment);
    expect($paymentRecord->assessment_hash)->toBe($assessment->approved_hash)
        ->and($paymentRecord->status)->toBe('provider_confirmed')
        ->and((int) $paymentRecord->provider_collected_minor)->toBe($expected);
    $order = app(PermitOrderWorkflow::class)->existing($assessmentId, $assessment->approved_hash);
    $invoice = $order->invoices()->sole();
    $minor = fn ($amount) => (int) round((float) $amount * 100);
    expect($minor($order->grand_total))->toBe($expected)
        ->and($order->items->pluck('sku')->sort()->values()->all())->toBe(['TEST-MEASURED-AREA', 'TEST-MEASURED-BASE', 'TEST-MEASURED-OCCUPATION'])
        ->and($invoice->state)->toBe('paid')
        ->and($minor($invoice->grand_total))->toBe($expected)
        ->and($invoice->items->pluck('total')->map($minor)->sort()->values()->all())->toBe([$minor($employeeFee), 200, $minor($areaFee)])
        ->and(app(PilotActivation::class)->current())->toBeNull();
})->with('signed area fee boundaries');
