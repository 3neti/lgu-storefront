<x-admin::layouts>
    <x-slot:title>Permit office inbox</x-slot:title>
    <div class="flex flex-col gap-4 p-6">
        <h1 class="text-xl font-semibold">Permit office inbox</h1>
        @forelse ($work as $item)
            <a class="underline" href="{{ route('admin.business-permits.offices', $item->application_id) }}">
                {{ $item->business_name }} · {{ $item->office_name }}@if ($item->action === 'certify_office_work') · Certification @endif
            </a>
        @empty
            <p>No office tasks are assigned to you.</p>
        @endforelse
    </div>
</x-admin::layouts>
