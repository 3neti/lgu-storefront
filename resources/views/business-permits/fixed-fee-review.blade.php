<x-admin::layouts>
    <x-slot:title>Review fixed-fee revision</x-slot:title>
    <div class="permit-admin permit-admin__stack">
        @include('business-permits.admin-nav')
        <a class="permit-admin__back" href="{{ route('admin.permit-commissioning.fees.edit') }}#saved-fee-preview">← Back to saved fee rules</a>
        <h1 class="permit-admin__title">Review fixed-fee revision</h1>
        <p>{{ $record->name }} · Draft #{{ $record->id }} · {{ Str::headline($record->municipality_key) }}</p>
        <p><strong>Approved fee source</strong> · {{ $document['default']['authority'] }}</p>
        <p>Check each charge and the combined estimate. Publishing makes this revision available for selection. It does not activate the pilot.</p>
        @foreach ($scenarios as $scenario)
            <div class="permit-admin__card">
                @isset($scenario['sample_area'])
                    <p>Development review sample · 1 employee · {{ $scenario['sample_area'] }} m²</p>
                @endisset
                <x-permit-fee-breakdown
                    :result="$scenario['estimate']"
                    :classification-name="collect($scenario['businesses'])->map(fn ($sku) => $classificationNames[$sku] ?? $sku)->implode(' + ')"
                    :business-names="$classificationNames"
                />
            </div>
        @endforeach
        <form method="POST" action="{{ route('admin.permit-commissioning.fixed-fees.publish', $record->id) }}">
            @csrf
            <input type="hidden" name="token" value="{{ $token }}">
            <button class="primary-button">Publish fixed-fee revision</button>
        </form>
    </div>
</x-admin::layouts>
