<x-admin::layouts>
    <x-slot:title>Renewal fee rules</x-slot:title>

    <div class="permit-admin">
        @include('business-permits.admin-nav')
        <div class="permit-admin__heading">
            <div>
                <a class="permit-admin__back" href="{{ route('admin.permit-commissioning.fees.edit') }}">← Fee rules editor</a>
                <h1>Renewal fee rules</h1>
                <p>Configure business tax bands, formulas, and fees for development renewals. Publishing selects the reviewed revision for new submissions. Signed renewals keep their pinned revision.</p>
            </div>
        </div>

        @if (session('status'))
            <p role="status" class="permit-admin__notice permit-admin__notice--success">{{ session('status') }}</p>
        @endif
        @if ($errors->any())
            <ul role="alert" class="permit-admin__notice permit-admin__notice--error">
                @foreach ($errors->all() as $error)
                    <li>{{ $error }}</li>
                @endforeach
            </ul>
        @endif
        <p>{{ $selected ? "Selected renewal revision #{$selected}" : 'No renewal revision selected' }}</p>

        <form method="POST" action="{{ route('admin.permit-commissioning.renewal-fees.preview') }}" class="permit-admin__card flex flex-col gap-3">
            @csrf
            <label for="renewal-workflow">Published staff workflow</label>
            <select name="workflow" id="renewal-workflow" class="rounded border p-2" required>
                <option value="">Choose a workflow</option>
                @foreach ($workflows as $definition)
                    <option value="{{ $definition->id }}" @selected((int) old('workflow', $workflow) === (int) $definition->id)>
                        {{ $definition->municipality_key }} · v{{ $definition->version }} · #{{ $definition->id }}
                    </option>
                @endforeach
            </select>
            <label for="renewal-rules">Renewal rules (YAML)</label>
            <p id="renewal-rules-help" class="permit-admin__muted">Use integer centavos for bands and fees. Set the final band’s maximum to null for an open range. Group SKUs alphabetically with + and list fees charged once under premises_fees. A group fee replaces activity fees with the same code for that group.</p>
            <textarea name="rules" id="renewal-rules" rows="22" class="rounded border p-2 font-mono" aria-describedby="renewal-rules-help" required>{{ old('rules', $yaml) }}</textarea>
            <label for="renewal-samples">Sample gross receipts (pesos)</label>
            <p id="renewal-samples-help" class="permit-admin__muted">Enter one SKU and amount per line. Include both activities to preview a paired renewal.</p>
            <textarea name="samples" id="renewal-samples" rows="3" class="rounded border p-2 font-mono" aria-describedby="renewal-samples-help" required>{{ old('samples', $samples) }}</textarea>
            <button type="submit" class="primary-button self-start">Preview renewal assessment</button>
        </form>

        @if ($review)
            @php
                $money = fn (int $minor) => '₱'.number_format($minor / 100, 2);
                $calculations = $review['calculation']['activities'] ?? [array_key_first($review['activities']) => $review['calculation']];
            @endphp
            <section class="permit-admin__card" aria-label="Reviewed renewal assessment">
                <h2>Reviewed renewal assessment</h2>
                @foreach ($calculations as $sku => $calculation)
                    @php $band = $calculation['tax']['band']; @endphp
                    <p>
                        {{ $review['activities'][$sku] }} · Receipts {{ $money($calculation['adopted_receipts_minor']) }}
                        · Band {{ $money($band['min_minor']) }} to {{ $band['max_minor'] === null ? 'no upper limit' : $money($band['max_minor']) }}
                        · Base {{ $money($band['base_minor']) }}
                        @isset($band['rate'])
                            + {{ $band['rate']['numerator'] }}/{{ $band['rate']['denominator'] }} of receipts above {{ $money($band['rate']['excess_over_minor']) }}
                        @endisset
                    </p>
                @endforeach
                <table class="w-full text-left">
                    <thead><tr><th scope="col">Charge</th><th scope="col">Amount</th></tr></thead>
                    <tbody>
                        @foreach ($review['lines'] as $line)
                            <tr><td>{{ $line['description'] }}</td><td>₱{{ $line['amount'] }}</td></tr>
                        @endforeach
                    </tbody>
                </table>
                <p><strong>Preview total {{ $money($review['calculation']['total_minor']) }}</strong></p>
                <form method="POST" action="{{ route('admin.permit-commissioning.renewal-fees.publish') }}">
                    @csrf
                    <input type="hidden" name="token" value="{{ $token }}">
                    <button type="submit" class="primary-button">Publish reviewed renewal rules</button>
                </form>
            </section>
        @endif
    </div>
</x-admin::layouts>
