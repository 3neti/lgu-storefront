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
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\Yaml\Yaml;
use Tests\TestCase;
use Webkul\Customer\Models\Customer;
use Webkul\Product\Models\Product;
use Webkul\Sales\Repositories\InvoiceRepository;
use Webkul\User\Models\Admin;
use Webkul\User\Models\Role;

uses(TestCase::class);

dataset('fixed permit checkout selections', [
    'fish only' => ['MAYOR-FRESH-FISH-RETAILER', null, 102_500, true],
    'egg only' => ['MAYOR-EGG-DEALER', null, 102_500, true],
    'both businesses' => ['MAYOR-FRESH-FISH-RETAILER', 'MAYOR-EGG-DEALER', 202_500, true],
    'underpaid combined assessment' => ['MAYOR-FRESH-FISH-RETAILER', 'MAYOR-EGG-DEALER', 202_500, false],
]);

test('the submitted LOBs pin one published revision through assessment, order and invoice', function (string $first, ?string $second, int $expected, bool $paid) {
    $draft = Yaml::parseFile(__DIR__.'/../Fixtures/lob-fees.yaml');
    $draft['default']['components']['laminated-id']['product_sku'] = 'TEST-LAMINATED-ID';
    foreach ([...array_keys($draft['skus']), 'TEST-LAMINATED-ID'] as $sku) {
        $product = Product::firstOrCreate(['sku' => $sku], ['type' => 'virtual', 'attribute_family_id' => 1]);
        if (isset($draft['skus'][$sku])) {
            DB::table('product_flat')->updateOrInsert(['product_id' => $product->id, 'sku' => $sku], ['name' => $sku, 'status' => 1, 'visible_individually' => 1]);
        }
    }
    [$preparer, $verifier, $approver] = Admin::factory()->count(3)->create()->all();
    DB::table('permit_offices')->insert(['municipality_key' => 'fixed-lob-test', 'code' => 'treasury', 'name' => 'Treasury']);
    $revisions = app(FixedBusinessFees::class);
    config([
        'permit-workflow.fixed_business_revision_id' => null,
        'permit-workflow.rule_revision_id' => null, 'permit-workflow.staff_definition_id' => null,
    ]);
    $this->actingAs($preparer, 'admin');
    $saveAndPublish = function (array $rules, string $name) use ($revisions): int {
        $this->post(route('admin.permit-commissioning.fees.calculate'), [
            'sample' => 'saved-fees', 'intent' => 'import', 'municipality' => 'fixed-lob-test',
            'draft_name' => $name, 'draft_yaml' => Yaml::dump($rules, 8),
        ])->assertOk();
        $saved = PermitFeePreviewDraft::where('name', $name)->sole();
        $publish = route('admin.permit-commissioning.fixed-fees.publish', $saved->id);
        $this->from(route('admin.permit-commissioning.fees.edit'))->post($publish, ['token' => str_repeat('0', 64)])
            ->assertSessionHasErrors('fixed_fees');
        $review = $this->get(route('admin.permit-commissioning.fixed-fees.review', $saved->id))
            ->assertOk()->assertSee('Approved fee source');
        expect($review->viewData('scenarios'))->toHaveCount(3);
        $selectedBefore = $revisions->selectedId();
        $this->post($publish, ['token' => $review->viewData('token')])->assertRedirect();
        expect($revisions->selectedId())->toBe($selectedBefore);
        $published = $revisions->published()->where('municipality_key', 'fixed-lob-test')->latest('id')->first();
        $this->post(route('admin.permit-commissioning.fixed-fees.select'), ['revision' => $published->id])->assertRedirect();

        return (int) $published->id;
    };
    $unrelatedRole = Role::factory()->create(['permission_type' => 'custom', 'permissions' => ['business-permits']]);
    $unrelated = Admin::factory()->create(['role_id' => $unrelatedRole->id]);
    $this->actingAs($unrelated, 'admin')->post(route('admin.permit-commissioning.fixed-fees.select'), ['revision' => 1])->assertStatus(401);
    $this->actingAs($preparer, 'admin');
    $revision = $saveAndPublish($draft, 'First fixed-fee draft');
    expect(app(PilotActivation::class)->current())->toBeNull();
    $customer = Customer::factory()->create();
    $application = BusinessPermitApplication::factory()->create(['customer_id' => $customer->id, 'fee_sku' => $first, 'status' => 'draft']);
    $this->actingAs($customer, 'customer')->get(route('business-permits.edit', $application))
        ->assertOk()->assertSee('Second line of business (optional)');
    $this->post(route('business-permits.submit', $application), ['second_business' => $first])
        ->assertSessionHasErrors('second_business');
    $this->post(route('business-permits.submit', $application), ['second_business' => $second])->assertSessionHasNoErrors()->assertRedirect();
    $pin = app(PermitRulePin::class)->find($application->id);
    expect((int) $pin['revision_id'])->toBe($revision)->and($pin['businesses'])->toBe(array_values(array_filter([$first, $second])));
    $draft['categories']['food-retail']['components']['mayors-permit']['minor'] = 120_000;
    $this->actingAs($preparer, 'admin');
    $newRevision = $saveAndPublish($draft, 'Replacement fixed-fee draft');
    $newApplication = BusinessPermitApplication::factory()->create(['customer_id' => $customer->id, 'fee_sku' => $first, 'status' => 'draft']);
    $this->actingAs($customer, 'customer')->post(route('business-permits.submit', $newApplication), ['second_business' => $second])
        ->assertSessionHasNoErrors()->assertRedirect();
    $newPin = app(PermitRulePin::class)->find($newApplication->id);
    expect((int) $newPin['revision_id'])->toBe($newRevision)
        ->and(array_column($newPin['fixed_business_lines'], 'amount'))->toBe($second ? ['25.00', '1200.00', '1200.00'] : ['25.00', '1200.00'])
        ->and((int) app(PermitRulePin::class)->find($application->id)['revision_id'])->toBe($revision)
        ->and(app(PilotActivation::class)->current())->toBeNull();

    $workflow = app(ApplicationWorkflow::class);
    $workflow->review($application->id, ApplicationStatus::UnderReview, $preparer->id, $preparer->name, null);
    $workflow->review($application->id, ApplicationStatus::Reviewed, $preparer->id, $preparer->name, null);
    $assessments = app(AssessmentWorkflow::class);
    $id = $assessments->start($application->id, $preparer->id, $preparer->name);
    $charges = DB::table('business_permit_assessment_lines')->where('assessment_id', $id);
    expect($charges->pluck('amount')->all())->toBe($second ? ['25.00', '1000.00', '1000.00'] : ['25.00', '1000.00']);
    $assessments->submit($id, $preparer->id, $preparer->name);
    $assessments->verify($id, $verifier->id, $verifier->name);
    $assessments->approve($id, $approver->id, $approver->name);
    DB::table('product_flat')->where('sku', $first)->update(['price' => 2000]);
    $provider = new class($paid) extends XChangePartnerClient
    {
        public ?int $requested = null;

        public function __construct(private bool $paid) {}

        public function enabled(): bool
        {
            return true;
        }

        public function issue(object $payment, string $secret): string
        {
            $this->requested = (int) $payment->amount_minor;

            return 'TEST-FIXED-LOB';
        }

        public function attempt(object $payment, string $code): array
        {
            return ['reference' => 'TEST-FIXED-LOB', 'expires_at' => now()->addHour()->toIso8601String(), 'image' => base64_encode('test')];
        }

        public function inquiry(object $payment, string $code): array
        {
            return ['target_amount_minor' => (int) $payment->amount_minor, 'collected_total_minor' => $payment->amount_minor - ($this->paid ? 0 : 1),
                'is_fully_collected' => $this->paid, 'is_terminal' => true];
        }
    };
    app()->instance(XChangePartnerClient::class, $provider);
    $payments = app(PaymentWorkflow::class);
    $payment = $payments->prepare($id, $preparer->id);
    expect($payments->prepare($id, $preparer->id))->toBe($payment);
    $this->get(route('business-permits.payment.show', $payment))->assertOk()->assertSee('View Bagisto order');
    $inbox = route('business-permits.inbox');
    $openAssessment = route('business-permits.inbox.open', ['assessment', $payment]);
    $this->get($inbox)->assertOk()->assertSee('1 unread update')->assertSee('Assessment ready');
    $this->post($openAssessment)->assertRedirect(route('business-permits.payment.show', $payment));
    $this->post($openAssessment)->assertRedirect();
    $this->get($inbox)->assertOk()->assertSee('0 unread updates');
    expect(DB::table('permit_inbox_reads')->where('customer_id', $customer->id)->count())->toBe(1);

    $assessment = DB::table('business_permit_assessments')->find($id);
    $order = app(PermitOrderWorkflow::class)->existing($id, $assessment->approved_hash);
    expect((float) $assessment->submitted_total)->toBe((float) ($expected / 100))
        ->and((float) $order->grand_total)->toBe((float) ($expected / 100))
        ->and($order->items)->toHaveCount($second ? 3 : 2)
        ->and($order->items->where('sku', 'TEST-LAMINATED-ID'))->toHaveCount(1);
    expect(fn () => app(InvoiceRepository::class)->create([
        'order_id' => $order->id, 'invoice' => ['items' => $order->items->mapWithKeys(fn ($item) => [$item->id => 1])->all()],
    ]))->toThrow(ValidationException::class, 'exact provider confirmation');
    $payments->initiate($payment, $customer->id);
    expect($provider->requested)->toBe($expected);
    $payments->check($payment, $customer->id);
    if ($paid) {
        $payments->check($payment, $customer->id);
        $invoice = $order->invoices()->sole();
        expect($invoice->state)->toBe('paid')->and((float) $invoice->grand_total)->toBe((float) ($expected / 100));
    } else {
        expect($order->invoices()->exists())->toBeFalse()
            ->and(DB::table('business_permit_payment_requests')->find($payment)->status)->toBe('review_required');
        $this->post($openAssessment)->assertNotFound();
    }
    $outsider = Customer::factory()->create(['channel_id' => core()->getCurrentChannel()->id]);
    $this->actingAs($outsider, 'customer')->get($inbox)->assertOk()->assertDontSee('Assessment ready');
    $this->post($openAssessment)->assertNotFound();
})->with('fixed permit checkout selections');
