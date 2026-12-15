<?php

use App\Domain\BusinessPermits\ApplicationStatus;
use App\Domain\BusinessPermits\ApplicationWorkflow;
use App\Domain\BusinessPermits\AssessmentWorkflow;
use App\Domain\BusinessPermits\BusinessPermitApplication;
use App\Domain\BusinessPermits\FixedBusinessFees;
use App\Domain\BusinessPermits\PaymentWorkflow;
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
    $revisions = app(FixedBusinessFees::class);
    $revision = $revisions->publish('fixed-lob-test', $draft, $preparer->id);
    config([
        'permit-workflow.fixed_business_revision_id' => $revision,
        'permit-workflow.rule_revision_id' => null, 'permit-workflow.staff_definition_id' => null,
    ]);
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
    config(['permit-workflow.fixed_business_revision_id' => $revisions->publish('fixed-lob-test', $draft, $preparer->id)]);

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
    }
})->with('fixed permit checkout selections');
