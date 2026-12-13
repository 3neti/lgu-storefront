<x-admin::layouts>
    <x-slot:title>Permit release</x-slot:title>
    <div class="flex flex-col gap-5 p-6">
        <div><h1 class="text-2xl font-bold">Permit authorization and release</h1><p class="mt-2 text-gray-500">Applications with recorded official receipts.</p></div>
        <section class="overflow-x-auto rounded-xl bg-white p-6 shadow dark:bg-gray-900"><table class="w-full text-left text-sm"><thead><tr class="border-b"><th class="p-2">Business</th><th class="p-2">Classification</th><th class="p-2">Official receipt</th><th class="p-2">Status</th><th></th></tr></thead><tbody>
            @forelse ($applications as $application)<tr class="border-b"><td class="p-2">{{ $application->business_name }}</td><td class="p-2">{{ $application->fee_name }}</td><td class="p-2">{{ $application->receipt_number }}</td><td class="p-2">{{ $application->released_at ? 'Release recorded' : ($application->authorized_at ? 'Authorized · Awaiting release' : 'Awaiting authorization') }}</td><td class="p-2"><a class="text-blue-700 underline" href="{{ route('admin.permit-release.show', $application->id) }}">View</a></td></tr>
            @empty<tr><td colspan="5" class="p-3 text-gray-500">No applications with recorded receipts.</td></tr>@endforelse
        </tbody></table><div class="mt-4">{{ $applications->links() }}</div></section>
    </div>
</x-admin::layouts>
