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
            @if ($collection)
                <p class="mt-3 text-sm">Record the official receipt number issued through your municipality’s authorized process for each group.</p>
                @foreach ($allocations as $group => $minor)
                    @php($suffix = $group === 'general' ? '' : '-'.$group)
                    <div class="mt-4 border-t pt-3">
                        <h3 class="font-semibold">{{ \App\Domain\BusinessPermits\ReceiptGroups::label($group) }} · ₱{{ sprintf('%d.%02d', intdiv($minor, 100), $minor % 100) }}</h3>
                        @if ($entry = $receipts->get($group))
                            <p>Receipt {{ $entry->receipt_number }} · {{ $entry->receipt_date }}</p>
                            <p class="text-sm">Recorded by {{ $entry->recorded_by_name }} · {{ $entry->recorded_at }} UTC</p>
                        @else
                            <form class="mt-2 flex max-w-xl flex-col gap-2" method="POST" action="{{ route('admin.permit-treasury.receipt', $record->id) }}">
                                @csrf
                                <input type="hidden" name="receipt_group" value="{{ $group }}">
                                <label for="receipt_number{{ $suffix }}">Official receipt number</label>
                                <input class="rounded border p-2" id="receipt_number{{ $suffix }}" name="receipt_number" maxlength="100" value="{{ old('receipt_group') === $group ? old('receipt_number') : '' }}" required>
                                <label for="receipt_date{{ $suffix }}">Receipt date</label>
                                <input class="rounded border p-2" id="receipt_date{{ $suffix }}" name="receipt_date" type="date" value="{{ old('receipt_group') === $group ? old('receipt_date') : '' }}" required>
                                <button class="primary-button self-start" type="submit">Record receipt details</button>
                            </form>
                        @endif
                    </div>
                @endforeach
            @else<p class="mt-3 text-sm">Record the treasury collection first.</p>@endif
        </section>
    </div>
</x-admin::layouts>
