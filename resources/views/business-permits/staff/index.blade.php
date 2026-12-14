<x-admin::layouts>
    <x-slot:title>Business permit review</x-slot:title>
    <a class="m-6 underline" href="{{ route('admin.business-permits.office-inbox') }}">Office inbox</a>
    <div class="flex flex-col gap-5 p-6">
        <div><p class="text-sm text-gray-500">MUNICIPAL SERVICES</p><h1 class="text-2xl font-bold">Business permit review</h1><p class="mt-2 text-gray-500">Applications submitted by business owners and awaiting review.</p></div>
        <div class="overflow-x-auto rounded-xl bg-white p-5 shadow dark:bg-gray-900">
            @if ($applications->isEmpty())
                <p class="p-5 text-gray-500">No applications are waiting for review.</p>
            @else
                <table class="w-full text-left text-sm"><thead><tr class="border-b"><th class="p-3">Business</th><th class="p-3">Classification</th><th class="p-3">Status</th><th class="p-3">Last updated</th><th class="p-3"></th></tr></thead><tbody>
                @foreach ($applications as $application)<tr class="border-b"><td class="p-3 font-semibold">{{ $application->business_name }}</td><td class="p-3">{{ $application->fee_name }}</td><td class="p-3">{{ $application->status->label() }}</td><td class="p-3">{{ $application->updated_at->format('M d, Y H:i') }}</td><td class="p-3"><a class="text-blue-700 underline" href="{{ route('admin.business-permits.show', $application) }}">Review</a></td></tr>@endforeach
                </tbody></table><div class="mt-4">{{ $applications->links() }}</div>
            @endif
        </div>
    </div>
</x-admin::layouts>
