<x-admin::layouts>
    <x-slot:title>Business permit review</x-slot:title>
    <div class="permit-admin">
        @include('business-permits.admin-nav')
        <div class="permit-admin__heading">
            <div>
                <h1>Business permit review</h1>
                <p>Review new applications and request corrections when needed.</p>
            </div>
        </div>
        <div class="permit-admin__table">
            @if ($applications->isEmpty())
                <p class="permit-admin__empty">No applications are waiting for review.</p>
            @else
                <table class="w-full text-left text-sm"><thead><tr class="border-b"><th class="p-3">Business</th><th class="p-3">Classification</th><th class="p-3">Status</th><th class="p-3">Last updated</th><th scope="col">Action</th></tr></thead><tbody>
                @foreach ($applications as $application)<tr class="border-b"><td class="p-3 font-semibold">{{ $application->business_name }}</td><td class="p-3">{{ $application->fee_name }}</td><td class="p-3"><span class="permit-admin__pill">{{ $application->status->label() }}</span></td><td class="p-3">{{ $application->updated_at->format('M d, Y H:i') }}</td><td class="p-3"><a class="permit-admin__back" href="{{ route('admin.business-permits.show', $application) }}">Review</a></td></tr>@endforeach
                </tbody></table><div class="mt-4">{{ $applications->links() }}</div>
            @endif
        </div>
    </div>
</x-admin::layouts>
