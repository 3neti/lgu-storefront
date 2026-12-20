<x-admin::layouts>
    <x-slot:title>Review application</x-slot:title>
    <div class="permit-admin">
        @include('business-permits.admin-nav')

        <div><a class="permit-admin__back" href="{{ route('admin.business-permits.index') }}">← Review queue</a><h1 class="mt-3 permit-admin__title">{{ $application->business_name }}</h1><p class="mt-1 permit-admin__muted">{{ $application->status->label() }} · Application #{{ $application->id }}</p></div>
        @if ($hasWorkflow)<a class="permit-admin__back" href="{{ route('admin.business-permits.offices', $application) }}">Office coordination</a>@endif
        @if (session('status'))<p role="status" class="permit-admin__notice permit-admin__notice--success">{{ session('status') }}</p>@endif
        @if ($errors->any())<div role="alert" class="permit-admin__notice permit-admin__notice--error"><ul>@foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>@endif
        <div class="grid gap-5 lg:grid-cols-2">
            <section class="permit-admin__card"><h2 class="text-lg font-semibold">{{ $application->isRenewal() ? 'Renewal details' : 'Application details' }}</h2><dl class="mt-4 grid gap-4 text-sm">
                @foreach (['Business name' => $application->business_name, 'Owner or representative' => $application->owner_name, 'Business address' => $application->business_address, 'Nature of business' => $application->nature_of_business, 'Contact number' => $application->contact_number, 'Selected fee classification' => $application->fee_name] as $label => $value)<div><dt class="text-gray-500">{{ $label }}</dt><dd class="mt-1 font-medium">{{ $value }}</dd></div>@endforeach
            </dl><p class="mt-5 text-sm text-gray-500">The selected fee is a reference, not an assessment or permit approval.</p></section>
            @if ($supportingDocumentLabels)
                <section class="permit-admin__card" aria-labelledby="permit-supporting-document-heading">
                    <h2 id="permit-supporting-document-heading" class="text-lg font-semibold">Supporting documents</h2>
                    <ul class="mt-3 list-disc pl-5">
                        @foreach ($supportingDocumentLabels as $label)
                            <li>{{ $label }}</li>
                        @endforeach
                    </ul>
                </section>
            @endif
            <section class="permit-admin__card"><h2 class="text-lg font-semibold">Review actions</h2>
                @if ($application->status === \App\Domain\BusinessPermits\ApplicationStatus::Submitted)
                    <form class="mt-4" method="POST" action="{{ route('admin.business-permits.review', $application) }}">@csrf<input type="hidden" name="status" value="under_review"><button class="primary-button" type="submit">Start review</button></form>
                @elseif ($application->status === \App\Domain\BusinessPermits\ApplicationStatus::UnderReview)
                    <form class="mt-4 flex flex-col gap-3" method="POST" action="{{ route('admin.business-permits.review', $application) }}">@csrf<label for="note" class="text-sm font-medium">Review note{{ $application->isRenewal() ? '' : ' (required and visible to the applicant when requesting changes)' }}</label><textarea id="note" name="note" rows="4" maxlength="2000" class="w-full rounded border border-gray-300 p-3">{{ old('note') }}</textarea><div class="flex flex-wrap gap-3">@unless ($application->isRenewal())<button class="secondary-button" type="submit" name="status" value="changes_requested">Request changes</button>@endunless<button class="primary-button" type="submit" name="status" value="reviewed">Complete review</button></div></form>
                @else
                    <p class="mt-4 text-sm text-gray-500">No review action is available at this stage.</p>
                @endif
                <p class="mt-5 text-sm text-gray-500">Completing review sends the application to office coordination or assessment.</p>
            </section>
        </div>
        <section class="permit-admin__card"><h2 class="text-lg font-semibold">Activity history</h2><ol class="mt-4 space-y-4 text-sm">@forelse ($events as $event)<li class="border-b pb-3"><strong>{{ \App\Domain\BusinessPermits\ApplicationStatus::from($event->to_status)->label() }}</strong> · {{ $event->actor_name }} ({{ $event->actor_type }})<br><span class="text-gray-500">{{ $event->created_at }}</span>@if ($event->note)<p class="mt-1">{{ $event->note }}</p>@endif</li>@empty<li class="text-gray-500">No activity yet.</li>@endforelse</ol></section>
    </div>
</x-admin::layouts>
