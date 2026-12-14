<x-admin::layouts>
    <x-slot:title>Permit assessments</x-slot:title>
    <div class="permit-admin">
        @include('business-permits.admin-nav')
        <div class="permit-admin__heading">
            <div>
                <h1>Permit assessments</h1>
                <p>Prepare, verify, and approve fee assessments for reviewed applications.</p>
            </div>
        </div>
        @if ($errors->any())<div role="alert" class="permit-admin__notice permit-admin__notice--error">@foreach ($errors->all() as $error)<p>{{ $error }}</p>@endforeach</div>@endif
        <div class="permit-admin__table">@if ($applications->isEmpty())<p class="permit-admin__empty">No reviewed applications are ready for assessment.</p>@else
            <table class="w-full text-left text-sm"><thead><tr class="border-b"><th class="p-3">Business</th><th class="p-3">Selected classification</th><th class="p-3">Assessment</th><th scope="col">Action</th></tr></thead><tbody>
            @foreach ($applications as $application)<tr class="border-b"><td class="p-3 font-semibold">{{ $application->business_name }}</td><td class="p-3">{{ $application->fee_name }}</td><td class="p-3">@if ($application->waiting_for_office)<span class="permit-admin__pill permit-admin__pill--warning">Waiting for {{ $application->waiting_for_office }}</span>@else<span class="permit-admin__pill">{{ $application->assessment_status ? ucfirst($application->assessment_status) : 'Not started' }}</span>@endif</td><td class="p-3">@if ($application->assessment_id)<a class="permit-admin__back" href="{{ route('admin.permit-assessments.show', $application->assessment_id) }}">Open</a>@elseif ($application->waiting_for_office)<span class="permit-admin__muted">Office work pending</span>@else<form method="POST" action="{{ route('admin.permit-assessments.start', $application->id) }}">@csrf<button class="primary-button" type="submit">Start assessment</button></form>@endif</td></tr>@endforeach
            </tbody></table><div class="mt-4">{{ $applications->links() }}</div>@endif</div>
    </div>
</x-admin::layouts>
