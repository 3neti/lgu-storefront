<x-admin::layouts>
    <x-slot:title>Review fee revision</x-slot:title>
    <div class="permit-admin permit-admin__stack">
        @include('business-permits.admin-nav')
        <a class="permit-admin__back" href="{{ route('admin.permit-commissioning.fees.edit') }}#saved-fee-preview">← Back to saved fee rules</a>
        <h1 class="permit-admin__title">Review fee revision</h1>
        <p>{{ $record->name }} · Draft #{{ $record->id }} · {{ Str::headline($record->municipality_key) }}</p>
        <p><strong>Approved fee source</strong> · {{ $document['default']['authority'] }}</p>
        <p>Check each charge and the combined estimate. Publishing makes this revision available for selection. It does not activate the pilot.</p>
        @if ($errors->any())
            <ul class="permit-admin__notice permit-admin__notice--error" role="alert">
                @foreach ($errors->all() as $message)<li>{{ $message }}</li>@endforeach
            </ul>
        @endif
        @if ($blockers)
            <div class="permit-admin__notice permit-admin__notice--warning" role="alert">
                <h2 class="font-semibold">Resolve these items before publishing</h2>
                <ul class="list-disc pl-5">
                    @foreach ($blockers as $blocker)<li>{{ $blocker }}</li>@endforeach
                </ul>
                <a class="underline" href="{{ route('admin.permit-commissioning.questions.show') }}">Review application questions</a>
            </div>
        @elseif ($questionRevision)
            <p>Measured fees use signed answers from <a class="underline" href="{{ route('admin.permit-commissioning.questions.review', $questionRevision) }}">question revision #{{ $questionRevision }}</a>.</p>
        @endif
        @foreach ($scenarios as $scenario)
            <div class="permit-admin__card">
                @isset($scenario['sample_inputs'])
                    <p>
                        Sample inputs
                        @isset($scenario['sample_inputs']['employee_count']) · Employee count {{ $scenario['sample_inputs']['employee_count'] }} @endisset
                        @isset($scenario['sample_inputs']['floor_area_m2']) · {{ $scenario['sample_inputs']['floor_area_m2'] }} m² @endisset
                    </p>
                @endisset
                <x-permit-fee-breakdown
                    :result="$scenario['estimate']"
                    :classification-name="collect($scenario['businesses'])->map(fn ($sku) => $classificationNames[$sku] ?? $sku)->implode(' + ')"
                    :business-names="$classificationNames"
                />
            </div>
        @endforeach
        @if ($token)
            <form method="POST" action="{{ route('admin.permit-commissioning.fixed-fees.publish', $record->id) }}">
                @csrf
                <input type="hidden" name="token" value="{{ $token }}">
                <button class="primary-button">{{ $questionRevision ? 'Publish measured-fee revision' : 'Publish fixed-fee revision' }}</button>
            </form>
        @endif
    </div>
</x-admin::layouts>
