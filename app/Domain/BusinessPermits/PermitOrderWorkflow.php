<?php

namespace App\Domain\BusinessPermits;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Webkul\Checkout\Models\Cart;
use Webkul\Customer\Models\Customer;
use Webkul\Product\Models\Product;
use Webkul\Sales\Models\Order;
use Webkul\Sales\Models\OrderAddress;
use Webkul\Sales\Models\OrderItem;
use Webkul\Sales\Repositories\InvoiceRepository;
use Webkul\Sales\Repositories\OrderRepository;

final class PermitOrderWorkflow
{
    public function cancelUnpaidCheckout(object $assessment, object $payment): void
    {
        $order = $this->existing($assessment->id, $assessment->approved_hash);
        if (! $order || $order->invoices()->exists() || ! app(OrderRepository::class)->cancel($order)) {
            throw ValidationException::withMessages(['correction' => 'The unpaid order could not be canceled.']);
        }
        DB::table('business_permit_payment_requests')->where('id', $payment->id)->update(['status' => 'superseded', 'updated_at' => now()]);
    }

    public function assessmentFees(?array $pin): ?array
    {
        if (isset($pin['building'])) {
            return ['Commissioned rule #'.$pin['revision_id'].' / engineering' => ['product_sku' => $pin['sku']]];
        }
        if (isset($pin['renewal_lines'])) {
            $products = [];
            foreach ($pin['renewal_lines'] as $source => $line) {
                $code = substr($source, strlen('Renewal fee / '));
                $products[$source] = $line + ['product_sku' => 'DEV-RENEWAL-'.strtoupper($code)];
            }

            return $products;
        }

        return $pin['fixed_business_lines'] ?? null;
    }

    public function prepare(object $assessment, array $fees): Order
    {
        // The caller holds the assessment lock across payment and order preparation.
        if ($order = $this->existing($assessment->id, $assessment->approved_hash)) {
            $this->checkOrder($order, $assessment);

            return $order;
        }

        $application = BusinessPermitApplication::findOrFail($assessment->application_id);
        $customer = Customer::findOrFail($application->customer_id);
        $channel = core()->getDefaultChannel();
        $lines = json_decode($assessment->snapshot_data, true, flags: JSON_THROW_ON_ERROR)['lines'];
        $items = [];
        foreach ($lines as $line) {
            $sku = $fees[$line['source_reference']]['product_sku'] ?? null;
            $product = Product::where('sku', $sku)->where('type', 'virtual')->first();
            if (! $product) {
                throw ValidationException::withMessages(['payment' => 'An approved fee product is unavailable.']);
            }
            $items[] = [
                'product_id' => $product->id, 'product_type' => $product->getMorphClass(), 'sku' => $sku,
                'name' => $line['description'], 'type' => 'virtual', 'qty_ordered' => 1,
                'price' => $line['amount'], 'base_price' => $line['amount'], 'total' => $line['amount'], 'base_total' => $line['amount'],
                'additional' => [
                    'permit_assessment_id' => $assessment->id, 'permit_assessment_hash' => $assessment->approved_hash,
                    'permit_assessment_line_id' => $line['id'],
                ],
            ];
        }

        $cart = Cart::create([
            'channel_id' => $channel->id, 'customer_id' => $customer->id, 'is_active' => false, 'is_guest' => false,
            'global_currency_code' => 'PHP', 'base_currency_code' => 'PHP', 'cart_currency_code' => 'PHP', 'channel_currency_code' => 'PHP',
        ]);
        $total = $assessment->submitted_total;

        return app(OrderRepository::class)->create([
            'cart_id' => $cart->id,
            'channel_id' => $channel->id, 'channel_type' => $channel->getMorphClass(), 'channel_name' => $channel->name,
            'customer_id' => $customer->id, 'customer_type' => $customer->getMorphClass(), 'is_guest' => false,
            'customer_email' => $customer->email, 'customer_first_name' => $customer->first_name, 'customer_last_name' => $customer->last_name,
            'base_currency_code' => 'PHP', 'channel_currency_code' => 'PHP', 'order_currency_code' => 'PHP',
            'grand_total' => $total, 'base_grand_total' => $total, 'sub_total' => $total, 'base_sub_total' => $total,
            'total_item_count' => count($items), 'total_qty_ordered' => count($items),
            'payment' => ['method' => 'moneytransfer', 'method_title' => 'Permit QR Ph'],
            'billing_address' => [
                'address_type' => OrderAddress::ADDRESS_TYPE_BILLING, 'first_name' => $customer->first_name,
                'last_name' => $customer->last_name, 'email' => $customer->email, 'address' => $application->business_address,
                'city' => '', 'country' => 'PH', 'phone' => $application->contact_number,
            ],
            'items' => $items,
        ]);
    }

    public function existing(int $assessmentId, string $hash): ?Order
    {
        return OrderItem::where('additional->permit_assessment_id', $assessmentId)
            ->where('additional->permit_assessment_hash', $hash)->first()?->order;
    }

    public function checkBeforePayment(object $assessment): void
    {
        if ($this->assessmentFees(app(PermitRulePin::class)->find($assessment->application_id)) === null) {
            return;
        }
        $order = $this->existing($assessment->id, $assessment->approved_hash);
        if (! $order) {
            throw ValidationException::withMessages(['payment' => 'The approved assessment has no linked order.']);
        }
        $this->checkOrder($order, $assessment);
    }

    public function checkInvoiceRequest(array $data): void
    {
        $order = Order::findOrFail($data['order_id']);
        $id = $order->items->first()?->additional['permit_assessment_id'] ?? null;
        if (! $id) {
            return;
        }
        $assessment = DB::table('business_permit_assessments')->find($id);
        if (! $assessment || $this->assessmentFees(app(PermitRulePin::class)->find($assessment->application_id)) === null) {
            return;
        }
        $order = Order::lockForUpdate()->findOrFail($order->id);
        app(AssessmentWorkflow::class)->assertApprovedSnapshot($assessment);
        $this->checkOrder($order, $assessment);
        $payment = DB::table('business_permit_payment_requests')->where('assessment_id', $id)->first();
        $expected = $order->items->mapWithKeys(fn ($item) => [$item->id => 1])->all();
        $requested = $data['invoice']['items'] ?? [];
        if (! $payment || $payment->status !== 'provider_confirmed' || $payment->assessment_hash !== $assessment->approved_hash
            || (int) $payment->amount_minor !== $this->minor($assessment->submitted_total)
            || (int) $payment->provider_collected_minor !== (int) $payment->amount_minor
            || (int) $payment->provider_target_minor !== (int) $payment->amount_minor
            || $order->invoices()->exists() || $requested != $expected) {
            throw ValidationException::withMessages(['payment' => 'The permit order requires exact provider confirmation and a single full invoice.']);
        }
    }

    public function invoiceIfLinked(object $payment): bool
    {
        $assessment = DB::table('business_permit_assessments')->find($payment->assessment_id);
        $fees = $this->assessmentFees(app(PermitRulePin::class)->find($assessment->application_id));
        if ($fees === null) {
            return false;
        }

        return DB::transaction(function () use ($payment, $assessment) {
            $linked = $this->existing($assessment->id, $assessment->approved_hash);
            if (! $linked) {
                throw ValidationException::withMessages(['payment' => 'The approved assessment has no linked order.']);
            }
            $order = Order::lockForUpdate()->findOrFail($linked->id);
            $this->checkOrder($order, $assessment);
            $stored = DB::table('business_permit_payment_requests')->find($payment->id);
            if ($stored->status !== 'provider_confirmed' || (int) $stored->provider_collected_minor !== (int) $stored->amount_minor
                || (int) $stored->provider_target_minor !== (int) $stored->amount_minor) {
                throw ValidationException::withMessages(['payment' => 'The linked order requires exact provider confirmation.']);
            }
            $created = ! $order->invoices()->exists();
            if ($created) {
                app(InvoiceRepository::class)->create([
                    'order_id' => $order->id, 'invoice' => [
                        'items' => $order->items->mapWithKeys(fn ($item) => [$item->id => 1])->all(),
                    ],
                ]);
            }
            $invoice = $order->invoices()->sole();
            if ($invoice->state !== 'paid' || $this->minor($invoice->grand_total) !== $this->minor($assessment->submitted_total)) {
                throw ValidationException::withMessages(['payment' => 'The invoice does not match the approved assessment.']);
            }

            return $created;
        });
    }

    public function hasRequiredInvoice(object $payment): bool
    {
        $assessment = DB::table('business_permit_assessments')->find($payment->assessment_id);
        if ($this->assessmentFees(app(PermitRulePin::class)->find($assessment->application_id)) === null) {
            return true;
        }

        $invoice = $this->existing($assessment->id, $assessment->approved_hash)?->invoices()->where('state', 'paid')->first();

        return $invoice && $this->minor($invoice->grand_total) === (int) $payment->amount_minor;
    }

    public function requirePaidInvoice(object $payment): void
    {
        if (! $this->hasRequiredInvoice($payment)) {
            throw ValidationException::withMessages(['collection' => 'Recover the paid Bagisto invoice before recording collection.']);
        }
    }

    private function checkOrder(Order $order, object $assessment): void
    {
        $snapshot = json_decode($assessment->snapshot_data, true, flags: JSON_THROW_ON_ERROR);
        $expected = array_map($this->minor(...), array_column($snapshot['lines'], 'amount', 'id'));
        $actual = $order->items->mapWithKeys(fn ($item) => [
            $item->additional['permit_assessment_line_id'] ?? 0 => $this->minor($item->total),
        ])->all();
        if ($order->order_currency_code !== 'PHP' || $order->status === Order::STATUS_CANCELED
            || $this->minor($order->grand_total) !== $this->minor($assessment->submitted_total)
            || $actual != $expected || $order->items->count() !== count($expected)) {
            throw ValidationException::withMessages(['payment' => 'The linked order no longer matches the approved assessment.']);
        }
    }

    private function minor(string $amount): int
    {
        [$pesos, $cents] = array_pad(explode('.', $amount, 2), 2, '');

        return (int) $pesos * 100 + (int) substr(str_pad($cents, 2, '0'), 0, 2);
    }
}
