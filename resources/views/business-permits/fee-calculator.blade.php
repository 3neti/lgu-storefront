<section class="permit-admin__card permit-admin__stack" id="fee-calculator" style="scroll-margin-top: 5rem">
    <h2>Permit pricing calculator</h2>
    <p class="permit-admin__muted">Change the sample values to try a scenario. Blank fields use the sample defaults. This estimate cannot be used for payment.</p>
    @if ($skus === [])
        <p>No active permit classifications are available. Add a permit classification to the catalogue to calculate an estimate.</p>
    @else
        <form id="permit-calculator-form" method="POST" action="{{ route('admin.permit-commissioning.fees.calculate') }}#fee-calculator" class="permit-admin__stack">
            @csrf
            <div class="permit-admin__fields">
                <label>Permit classification
                    <select name="sku">
                        <option value="">Use sample · {{ $classificationNames[$calculatorDefaults['sku']] }}</option>
                        @foreach ($classificationGroups as $group => $options)
                            <optgroup label="{{ $group }}">
                                @foreach ($options as $sku => $name)
                                    <option value="{{ $sku }}" @selected(old('sku', $calculatorInput['sku'] ?? $calculatorDefaults['sku']) === $sku)>{{ $name }} · {{ $group }}</option>
                                @endforeach
                            </optgroup>
                        @endforeach
                    </select>
                </label>
                <label>Employee count
                    <input name="employees" type="text" inputmode="numeric" pattern="0|[1-9][0-9]{0,5}|1000000" maxlength="7" title="Enter a whole number from 0 to 1,000,000." value="{{ old('employees', $calculatorInput['employees'] ?? $calculatorDefaults['employees']) }}">
                </label>
                <label>Business floor area (m²)
                    <input name="floor_area" type="text" inputmode="decimal" pattern="(?!0+(?:[.]0{1,2})?$)[0-9]{1,9}(?:[.][0-9]{1,2})?" maxlength="12" title="Enter a positive area with up to two decimal places." value="{{ old('floor_area', $calculatorInput['floor_area'] ?? $calculatorDefaults['floor_area']) }}">
                </label>
                <fieldset>
                    <legend class="text-sm font-semibold">Were the premises altered?</legend>
                    <div class="mt-2 flex gap-5">
                        @foreach (['no' => 'No', 'yes' => 'Yes'] as $value => $label)
                            <label class="permit-admin__check">
                                <input type="radio" name="altered" value="{{ $value }}" @checked((old('altered', $calculatorInput['altered'] ?? null) ?: $calculatorDefaults['altered']) === $value)>
                                {{ $label }}
                            </label>
                        @endforeach
                    </div>
                </fieldset>
            </div>
            <details id="permit-calculator-rules" @if ($errors->has('calculator_rules') || $errors->has('draft') || $errors->has('draft.*')) open @endif>
                <summary class="cursor-pointer">Edit draft rules</summary>
                <label class="mt-3">Draft fee rules (JSON)
                    <textarea name="calculator_rules" rows="14" maxlength="64000">{{ old('calculator_rules', $calculatorInput['calculator_rules'] ?? $calculatorDefaults['calculator_rules']) }}</textarea>
                </label>
                <p class="permit-admin__muted">The starting schedule uses synthetic rates. Use a distinct key for each fee component, enter fees in centavos, and write area limits as decimal strings in square metres. Use null for an open upper limit.</p>
            </details>
            <div class="flex flex-wrap items-center gap-3">
                <button class="primary-button">Calculate estimate</button>
                <a href="{{ route('admin.permit-commissioning.fees.edit') }}#fee-calculator">Reset sample</a>
            </div>
        </form>
    @endif
    @isset($calculatorResult)
        <div id="permit-calculator-result">
            <div class="permit-admin__stack">
                <x-permit-fee-breakdown :result="$calculatorResult" :classification-name="$classificationNames[$calculatorResult['sku']]" />
                <details>
                    <summary class="cursor-pointer">Catalogue coverage ({{ count($calculatorCoverage) }})</summary>
                    <p class="permit-admin__muted">These results use the sample answers above for every classification.</p>
                    <div class="max-h-96 overflow-auto" tabindex="0" role="region" aria-label="Catalogue pricing coverage">
                        <table class="w-full text-start">
                            <thead><tr><th class="p-2 text-start">Classification</th><th class="p-2 text-start">Outcome</th></tr></thead>
                            <tbody>
                                @foreach ($calculatorCoverage as $sku => $coverage)
                                    <tr><td class="p-2">{{ $classificationNames[$sku] }}</td><td class="p-2">{{ ucfirst(str_replace('_', ' ', $coverage['status'])) }}</td></tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                </details>
            </div>
        </div>
        <p id="permit-calculator-stale" hidden role="status">Inputs changed. Calculate again to update the estimate.</p>
    @endisset
</section>

@push('scripts')
    <script>
        (() => {
            const form = document.getElementById('permit-calculator-form');
            const result = document.getElementById('permit-calculator-result');
            const stale = document.getElementById('permit-calculator-stale');

            if (result) {
                form.addEventListener('input', () => {
                    result.hidden = true;
                    stale.hidden = false;
                });
            }
        })();
    </script>
@endpush
