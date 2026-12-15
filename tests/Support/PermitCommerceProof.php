<?php

namespace Tests\Support;

use App\Domain\BusinessPermits\AssessmentWorkflow;
use App\Domain\BusinessPermits\BusinessPermitApplication;
use App\Domain\BusinessPermits\PaymentWorkflow;
use Illuminate\Support\Facades\DB;
use LogicException;
use Webkul\Checkout\Models\Cart;
use Webkul\Customer\Models\Customer;
use Webkul\Product\Models\Product;
use Webkul\Sales\Models\Invoice;
use Webkul\Sales\Models\Order;
use Webkul\Sales\Models\OrderAddress;
use Webkul\Sales\Models\OrderItem;
use Webkul\Sales\Repositories\InvoiceRepository;
use Webkul\Sales\Repositories\OrderRepository;
use Webkul\User\Models\Admin;

final class PermitCommerceProof
{
    public function assess(Customer $customer, array $charges): int
    {
        [$preparer, $verifier, $approver] = Admin::factory()->count(3)->create()->all();
        $application = BusinessPermitApplication::factory()->create(['customer_id' => $customer->id, 'status' => 'reviewed']);
        $workflow = app(AssessmentWorkflow::class);
        $id = $workflow->start($application->id, $preparer->id, $preparer->name);
        foreach ($charges as $sku => $minor) {
            $workflow->addLine($id, [
                'description' => str($sku)->after('FEE-')->headline()->toString(),
                'source_reference' => $sku,
                'amount' => $this->money($minor),
            ], $preparer->id, $preparer->name);
        }
        $workflow->submit($id, $preparer->id, $preparer->name);
        $workflow->verify($id, $verifier->id, $verifier->name);
        $workflow->approve($id, $approver->id, $approver->name);

        return $id;
    }

    public function setCataloguePrice(string $sku, int $minor): void
    {
        $product = Product::firstOrCreate(['sku' => $sku], ['type' => 'virtual', 'attribute_family_id' => 1]);
        DB::table('product_attribute_values')->updateOrInsert([
            'product_id' => $product->id, 'attribute_id' => DB::table('attributes')->where('code', 'price')->value('id'),
        ], ['float_value' => $this->money($minor)]);
    }

    public function order(int $assessmentId): Order
    {
        return DB::transaction(function () use ($assessmentId) {
            $assessment = DB::table('business_permit_assessments')->lockForUpdate()->find($assessmentId);
            app(AssessmentWorkflow::class)->assertApprovedSnapshot($assessment);
            $existing = OrderItem::where('additional->permit_assessment_id', $assessmentId)
                ->where('additional->permit_assessment_hash', $assessment->approved_hash)->first();
            if ($existing) {
                return $existing->order;
            }

            $application = BusinessPermitApplication::findOrFail($assessment->application_id);
            $customer = Customer::findOrFail($application->customer_id);
            $channel = core()->getDefaultChannel();
            $lines = DB::table('business_permit_assessment_lines')->where('assessment_id', $assessmentId)
                ->whereNull('voided_at')->orderBy('id')->get();
            if ($lines->sum(fn ($line) => $this->minor($line->amount)) !== $this->minor($assessment->submitted_total)) {
                throw new LogicException('Assessment lines do not match the approved total.');
            }
            $items = $lines->map(function ($line) use ($assessment, $assessmentId) {
                $product = Product::where('sku', $line->source_reference)->where('type', 'virtual')->first();
                if (! $product) {
                    throw new LogicException('Missing virtual fee product for '.$line->source_reference);
                }

                return [
                    'product_id' => $product->id, 'product_type' => $product->getMorphClass(),
                    'sku' => $product->sku, 'name' => $line->description, 'type' => 'virtual', 'qty_ordered' => 1,
                    'price' => $line->amount, 'base_price' => $line->amount, 'total' => $line->amount, 'base_total' => $line->amount,
                    'additional' => [
                        'permit_assessment_id' => $assessmentId, 'permit_assessment_hash' => $assessment->approved_hash,
                        'permit_assessment_line_id' => $line->id,
                    ],
                ];
            })->all();
            $total = $assessment->submitted_total;
            // The native order listener expects a cart ID even when prices come from an assessment.
            $cart = Cart::factory()->create(['customer_id' => $customer->id, 'is_active' => false, 'is_guest' => false]);

            return app(OrderRepository::class)->create([
                'cart_id' => $cart->id,
                'channel_id' => $channel->id, 'channel_type' => $channel->getMorphClass(), 'channel_name' => $channel->name,
                'customer_id' => $customer->id, 'customer_type' => $customer->getMorphClass(), 'is_guest' => false,
                'customer_email' => $customer->email, 'customer_first_name' => $customer->first_name, 'customer_last_name' => $customer->last_name,
                'base_currency_code' => 'PHP', 'channel_currency_code' => 'PHP', 'order_currency_code' => 'PHP',
                'grand_total' => $total, 'base_grand_total' => $total, 'sub_total' => $total, 'base_sub_total' => $total,
                'total_item_count' => count($items), 'total_qty_ordered' => count($items),
                'payment' => ['method' => 'moneytransfer', 'method_title' => 'Simulated permit QR Ph'],
                'billing_address' => [
                    'address_type' => OrderAddress::ADDRESS_TYPE_BILLING, 'first_name' => $customer->first_name,
                    'last_name' => $customer->last_name, 'email' => $customer->email, 'address' => 'Synthetic address',
                    'city' => 'Test City', 'state' => 'Test Province', 'country' => 'PH', 'postcode' => '1000', 'phone' => '0000000000',
                ],
                'items' => $items,
            ]);
        });
    }

    public function invoice(int $orderId, int $paymentId): Invoice
    {
        return DB::transaction(function () use ($orderId, $paymentId) {
            $order = Order::lockForUpdate()->findOrFail($orderId);
            $payment = DB::table('business_permit_payment_requests')->find($paymentId);
            app(PaymentWorkflow::class)->validateCurrent($payment);
            $minor = (int) $payment->amount_minor;
            if ($payment->status !== 'provider_confirmed' || (int) $payment->provider_collected_minor !== $minor
                || (int) $payment->provider_target_minor !== $minor || $this->minor($order->grand_total) !== $minor
                || $order->order_currency_code !== $payment->currency || $order->items->isEmpty()
                || $order->items->contains(fn ($item) => (int) ($item->additional['permit_assessment_id'] ?? 0) !== (int) $payment->assessment_id
                    || ($item->additional['permit_assessment_hash'] ?? '') !== $payment->assessment_hash)) {
                throw new LogicException('The order requires exact confirmation of its bound assessment.');
            }

            return $order->invoices()->first() ?? app(InvoiceRepository::class)->create([
                'order_id' => $order->id, 'invoice' => ['items' => $order->items->mapWithKeys(fn ($item) => [$item->id => 1])->all()],
            ]);
        });
    }

    private function minor(string $amount): int
    {
        [$pesos, $cents] = explode('.', $amount, 2);

        return (int) $pesos * 100 + (int) substr(str_pad($cents, 2, '0'), 0, 2);
    }

    private function money(int $minor): string
    {
        return sprintf('%d.%02d', intdiv($minor, 100), $minor % 100);
    }
}
