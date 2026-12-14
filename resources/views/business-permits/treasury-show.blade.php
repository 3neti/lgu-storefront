<x-admin::layouts>
    <x-slot:title>Permit treasury record</x-slot:title>
    <div class="permit-admin">
        @include('business-permits.admin-nav')

        <div><a class="permit-admin__back" href="{{ route('admin.permit-treasury.index') }}">← Permit treasury</a><h1 class="mt-3 permit-admin__title">{{ $record->business_name }}</h1><p class="mt-2 permit-admin__muted">{{ $record->fee_name }} · {{ $record->owner_name }}</p></div>
        @if (session('status'))<p role="status" class="permit-admin__notice permit-admin__notice--success">{{ session('status') }}</p>@endif
        @if ($errors->any())<div role="alert" class="permit-admin__notice permit-admin__notice--error">@foreach ($errors->all() as $error)<p>{{ $error }}</p>@endforeach</div>@endif
        <section class="permit-admin__card"><h2 class="text-lg font-semibold">Provider-confirmed payment</h2><p class="mt-3">Amount: ₱{{ intdiv($record->amount_minor, 100) }}.{{ str_pad((string) ($record->amount_minor % 100), 2, '0', STR_PAD_LEFT) }}</p><p class="mt-2 text-sm">Reference: {{ $record->external_reference }}</p><p class="mt-2 text-sm">Provider confirmed: {{ $record->provider_confirmed_at }} UTC</p></section>
        <section class="permit-admin__card"><h2 class="text-lg font-semibold">Treasury collection</h2>
            @if ($collection)<p class="mt-3">Recorded by {{ $collection->recorded_by_name }} · {{ $collection->recorded_at }} UTC</p>
            @else<p class="mt-3 text-sm">Record the provider-confirmed amount in the treasury workflow.</p><form class="mt-4" method="POST" action="{{ route('admin.permit-treasury.collect', $record->id) }}">@csrf<button class="primary-button" type="submit">Record collection</button></form>@endif
        </section>
        <section class="permit-admin__card"><h2 class="text-lg font-semibold">Official receipt</h2>
            @if ($receipt)<p class="mt-3">Receipt {{ $receipt->receipt_number }} · {{ $receipt->receipt_date }}</p><p class="mt-2 text-sm">Recorded by {{ $receipt->recorded_by_name }} · {{ $receipt->recorded_at }} UTC</p>
            @elseif ($collection)<p class="mt-3 text-sm">Enter the details of the receipt issued through your municipality’s authorized process. This app does not issue the receipt.</p><form class="mt-4 flex max-w-xl flex-col gap-3" method="POST" action="{{ route('admin.permit-treasury.receipt', $record->id) }}">@csrf<label for="receipt_number">Official receipt number</label><input class="rounded border p-2" id="receipt_number" name="receipt_number" maxlength="100" value="{{ old('receipt_number') }}" required><label for="receipt_date">Receipt date</label><input class="rounded border p-2" id="receipt_date" name="receipt_date" type="date" value="{{ old('receipt_date') }}" required><button class="primary-button self-start" type="submit">Record receipt details</button></form>
            @else<p class="mt-3 text-sm">Record the treasury collection first.</p>@endif
        </section>
    </div>
</x-admin::layouts>
