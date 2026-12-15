<x-admin::layouts>
    <x-slot:title>Permit release</x-slot:title>
    <div class="permit-admin">
        @include('business-permits.admin-nav')

        <div><h1 class="permit-admin__title">Permit authorization and release</h1><p class="mt-2 permit-admin__muted">Applications with recorded official receipts.</p></div>
        <section class="permit-admin__table"><table class="w-full text-left text-sm"><thead><tr class="border-b"><th class="p-2">Business</th><th class="p-2">Classification</th><th class="p-2">Official receipt</th><th class="p-2">Status</th><th scope="col">Action</th></tr></thead><tbody>
            @forelse ($applications as $application)<tr class="border-b"><td class="p-2">{{ $application->business_name }}</td><td class="p-2">{{ $application->fee_name }}</td><td class="p-2">{{ $application->receipt_count > 1 ? $application->receipt_count.' recorded' : $application->receipt_number }}</td><td><span class="permit-admin__pill {{ $application->released_at ? 'permit-admin__pill--success' : 'permit-admin__pill--warning' }}">{{ $application->released_at ? 'Release recorded' : ($application->authorized_at ? 'Authorized · Awaiting release' : 'Awaiting authorization') }}</span></td><td class="p-2"><a class="permit-admin__back" href="{{ route('admin.permit-release.show', $application->id) }}">View</a></td></tr>
            @empty<tr><td colspan="5" class="p-3 text-gray-500">No applications with recorded receipts.</td></tr>@endforelse
        </tbody></table><div class="mt-4">{{ $applications->links() }}</div></section>
    </div>
</x-admin::layouts>
