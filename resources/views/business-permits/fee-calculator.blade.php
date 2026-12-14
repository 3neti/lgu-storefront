<section class="permit-admin__card permit-admin__stack" id="fee-calculator">
    <h2>Permit pricing calculator</h2>
    <p class="permit-admin__muted">Try any classification against a draft schedule. The example rates are synthetic. Employee and floor-area rules are available for preview.</p>
    <form method="POST" action="{{ route('admin.permit-commissioning.fees.calculate') }}#fee-calculator" class="permit-admin__stack">
        @csrf
        <div class="permit-admin__fields">
            <label>Permit classification
                <select name="sku" required>
                    <option value="">Choose a classification</option>
                    @foreach ($skus as $sku)
                        <option value="{{ $sku }}" @selected(old('sku', $calculatorInput['sku'] ?? '') === $sku)>{{ $sku }}</option>
                    @endforeach
                </select>
            </label>
            <label>Employee count
                <input name="employees" type="number" min="0" max="1000000" value="{{ old('employees', $calculatorInput['employees'] ?? '') }}">
            </label>
            <label>Business floor area (m²)
                <input name="floor_area" inputmode="decimal" value="{{ old('floor_area', $calculatorInput['floor_area'] ?? '') }}">
            </label>
            <label>Were the premises altered?
                <select name="altered">
                    <option value="">Unanswered</option>
                    <option value="no" @selected(old('altered', $calculatorInput['altered'] ?? '') === 'no')>No</option>
                    <option value="yes" @selected(old('altered', $calculatorInput['altered'] ?? '') === 'yes')>Yes</option>
                </select>
            </label>
        </div>
        <label>Draft fee rules (JSON)
            <textarea name="calculator_rules" rows="14" maxlength="64000" required>{{ old('calculator_rules', $calculatorDraft) }}</textarea>
        </label>
        <p class="permit-admin__muted">Use a distinct key for each fee component. Enter fees in centavos and band limits as decimal strings in square metres. Use null for an open upper limit.</p>
        <div><button class="primary-button">Calculate and check catalogue coverage</button></div>
    </form>
    @isset($calculatorResult)
        <x-permit-fee-breakdown :result="$calculatorResult" />
        <h3>Catalogue coverage</h3>
        <p class="permit-admin__muted">Coverage uses the sample answers above for every classification.</p>
        <div class="max-h-96 overflow-auto" tabindex="0" aria-label="Catalogue pricing coverage">
            <table class="w-full text-start">
                <thead><tr><th class="p-2 text-start">Classification</th><th class="p-2 text-start">Outcome</th></tr></thead>
                <tbody>
                    @foreach ($calculatorCoverage as $sku => $coverage)
                        <tr><td class="p-2">{{ $sku }}</td><td class="p-2">{{ ucfirst(str_replace('_', ' ', $coverage['status'])) }}</td></tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endisset
</section>
