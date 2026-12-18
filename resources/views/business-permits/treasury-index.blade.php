<x-admin::layouts>
    <x-slot:title>Permit treasury</x-slot:title>
    <div class="permit-admin">
        @include('business-permits.admin-nav')

        <div class="flex flex-wrap items-start justify-between gap-3"><div><h1 class="permit-admin__title">Permit treasury</h1><p class="mt-2 permit-admin__muted">Payments, official receipts, and renewal corrections.</p></div><div class="flex flex-wrap gap-2"><a class="secondary-button" href="{{ route('admin.permit-treasury.reconciliation') }}">Cross-service reconciliation</a><a class="secondary-button" href="{{ route('admin.permit-treasury.exceptions') }}">Treasury exceptions</a></div></div>
        <section class="permit-admin__table">
            <table class="w-full text-left text-sm"><thead><tr class="border-b"><th class="p-2">Business</th><th class="p-2">Classification</th><th class="p-2">Amount</th><th class="p-2">Treasury status</th><th scope="col">Action</th></tr></thead><tbody>
                @forelse ($payments as $payment)
                    <tr class="border-b"><td class="p-2">{{ $payment->business_name }}</td><td class="p-2">{{ $payment->fee_name }}</td><td class="p-2">₱{{ intdiv($payment->amount_minor, 100) }}.{{ str_pad((string) ($payment->amount_minor % 100), 2, '0', STR_PAD_LEFT) }}</td><td>@if ($payment->payment_status !== 'provider_confirmed')<span class="permit-admin__pill permit-admin__pill--warning">{{ $payment->payment_status === 'closed_unpaid' ? 'Closed unpaid' : 'Original QR requires reconciliation' }}</span>@elseif ($payment->adjustment_status)<span class="permit-admin__pill permit-admin__pill--warning">{{ match ($payment->adjustment_status) { 'treasury_review' => 'Treasury review required', 'reconciled' => $payment->adjustment_delta_minor < 0 ? 'Treasury overpayment reconciled' : 'Supplemental receipt reconciled', default => 'Supplemental payment and receipt hold' } }}</span>@else<span class="permit-admin__pill {{ $payment->receipt_completed_at ? 'permit-admin__pill--success' : 'permit-admin__pill--warning' }}">{{ $payment->receipt_completed_at ? 'Receipt coverage complete' : ($payment->collection_recorded_at ? 'Awaiting receipt' : 'Awaiting collection') }}</span>@endif</td><td class="p-2"><a class="permit-admin__back" href="{{ route('admin.permit-treasury.show', $payment->id) }}">View</a></td></tr>
                @empty<tr><td colspan="5" class="p-3 text-gray-500">No provider-confirmed payments.</td></tr>@endforelse
            </tbody></table><div class="mt-4">{{ $payments->links() }}</div>
        </section>
    </div>
</x-admin::layouts>
