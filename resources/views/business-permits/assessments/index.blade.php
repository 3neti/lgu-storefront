<x-admin::layouts>
    <x-slot:title>Permit assessments</x-slot:title>
    <div class="flex flex-col gap-5 p-6"><div><p class="text-sm text-gray-500">MUNICIPAL SERVICES</p><h1 class="text-2xl font-bold">Permit assessments</h1><p class="mt-2 text-gray-500">Applications that have completed staff review.</p></div>
        @if ($errors->any())<div role="alert" class="rounded bg-red-50 p-4 text-red-800">@foreach ($errors->all() as $error)<p>{{ $error }}</p>@endforeach</div>@endif
        <div class="overflow-x-auto rounded-xl bg-white p-5 shadow dark:bg-gray-900">@if ($applications->isEmpty())<p class="p-5 text-gray-500">No reviewed applications are ready for assessment.</p>@else
            <table class="w-full text-left text-sm"><thead><tr class="border-b"><th class="p-3">Business</th><th class="p-3">Selected classification</th><th class="p-3">Assessment</th><th class="p-3"></th></tr></thead><tbody>
            @foreach ($applications as $application)<tr class="border-b"><td class="p-3 font-semibold">{{ $application->business_name }}</td><td class="p-3">{{ $application->fee_name }}</td><td class="p-3">{{ $application->assessment_status ? ucfirst($application->assessment_status) : 'Not started' }}</td><td class="p-3">@if ($application->assessment_id)<a class="text-blue-700 underline" href="{{ route('admin.permit-assessments.show', $application->assessment_id) }}">Open</a>@else<form method="POST" action="{{ route('admin.permit-assessments.start', $application->id) }}">@csrf<button class="primary-button" type="submit">Start assessment</button></form>@endif</td></tr>@endforeach
            </tbody></table><div class="mt-4">{{ $applications->links() }}</div>@endif</div>
    </div>
</x-admin::layouts>
