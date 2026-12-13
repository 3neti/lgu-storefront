<x-admin::layouts>
    <x-slot:title>Permit treasury</x-slot:title>
    <div class="flex flex-col gap-5 p-6">
        <div><h1 class="text-2xl font-bold">Permit treasury</h1><p class="mt-2 text-gray-500">Provider-confirmed payments awaiting collection or receipt recording.</p></div>
        <section class="overflow-x-auto rounded-xl bg-white p-6 shadow dark:bg-gray-900">
            <table class="w-full text-left text-sm"><thead><tr class="border-b"><th class="p-2">Business</th><th class="p-2">Classification</th><th class="p-2">Amount</th><th class="p-2">Treasury status</th><th class="p-2"></th></tr></thead><tbody>
                @forelse ($payments as $payment)
                    <tr class="border-b"><td class="p-2">{{ $payment->business_name }}</td><td class="p-2">{{ $payment->fee_name }}</td><td class="p-2">₱{{ intdiv($payment->amount_minor, 100) }}.{{ str_pad((string) ($payment->amount_minor % 100), 2, '0', STR_PAD_LEFT) }}</td><td class="p-2">{{ $payment->receipt_number ? 'Receipt recorded' : ($payment->collection_recorded_at ? 'Awaiting receipt' : 'Awaiting collection') }}</td><td class="p-2"><a class="text-blue-700 underline" href="{{ route('admin.permit-treasury.show', $payment->id) }}">View</a></td></tr>
                @empty<tr><td colspan="5" class="p-3 text-gray-500">No provider-confirmed payments.</td></tr>@endforelse
            </tbody></table><div class="mt-4">{{ $payments->links() }}</div>
        </section>
    </div>
</x-admin::layouts>
