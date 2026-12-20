@php
    $sampleRoute = ($guidedFeePreview ?? false) ? ['resume' => 1] : [];
    if ($nativeTourSample ?? false) {
        $sampleRoute += ['permit_tour' => 1, 'tour_step' => 'estimate'];
    }
@endphp

<section class="permit-admin__card permit-admin__stack" id="fee-calculator" style="scroll-margin-top: 5rem">
    <h2>Preview fee estimates</h2>
    @if ($guidedFeePreview ?? false)
        <p class="permit-admin__muted">These estimates use the fee rules you entered. Change the sample answers to check how the same draft handles different cases.</p>
    @else
        <p>Complete the fee settings above, then click <strong>Preview fee rules</strong> to see the results for your draft.</p>
        <details @if (($nativeTourSample ?? false) || isset($calculatorResult) || isset($multiLobResult) || old('sample') === 'multi-lob' || $errors->hasAny(['sku', 'employees', 'floor_area', 'altered', 'calculator_rules', 'draft', 'draft.*'])) open @endif>
            <summary class="cursor-pointer">Try a sample estimate</summary>
            <div class="permit-admin__stack">
                <p class="permit-admin__muted">Practice with a sample schedule and example rates. These amounts are separate from the fee settings above.</p>
                @php
                    $showMultiLob = isset($multiLobResult) || old('sample') === 'multi-lob';
                @endphp
                <label for="permit-estimate-sample">Sample assessment
                    <select id="permit-estimate-sample" aria-controls="permit-micro-sample permit-bpls-sample permit-multi-lob-sample">
                        <option value="micro">Micro industry</option>
                        <option value="bpls">Seven-line BPLS assessment</option>
                        <option value="multi-lob" @selected($showMultiLob)>Fresh Fish Retailer and Egg Dealer</option>
                    </select>
                </label>
                <div id="permit-bpls-sample" hidden>
                    <p class="permit-admin__muted">The fixed amounts are the same ones used in the Bagisto order and invoice test. Revenue accounts and receipt groups are unassigned in this sample.</p>
                    <x-permit-fee-breakdown :result="$bplsSample" classification-name="Seven-line BPLS assessment" />
                </div>
                <div id="permit-multi-lob-sample" @if (! $showMultiLob) hidden @endif>
                    <p class="permit-admin__muted">Select either activity or both. Shared charges apply once. Rates are synthetic.</p>
                    <form id="permit-multi-lob-form" method="POST" action="{{ route('admin.permit-commissioning.fees.calculate', $sampleRoute) }}#fee-calculator" class="permit-admin__stack">
                        @csrf
                        <input type="hidden" name="sample" value="multi-lob">
                        <fieldset>
                            <legend>Lines of business</legend>
                            @foreach ($multiLobSample['businesses'] as $sku => $name)
                                <label class="permit-admin__check">
                                    <input type="checkbox" name="businesses[]" value="{{ $sku }}" @checked(in_array($sku, (array) old('businesses', $multiLobInput['businesses'] ?? array_keys($multiLobSample['businesses'])), true))>
                                    {{ $name }}
                                </label>
                            @endforeach
                        </fieldset>
                        <div class="permit-admin__fields">
                            <label>Employee count
                                <input name="employees" type="number" min="0" max="1000000" value="{{ old('employees', $multiLobInput['employees'] ?? 1) }}">
                            </label>
                            <label>Business floor area (m²)
                                <input name="floor_area" type="number" min="0.01" step="0.01" value="{{ old('floor_area', $multiLobInput['floor_area'] ?? '25.00') }}">
                            </label>
                            <label>Health fee scenario
                                <select name="health_scenario">
                                    @foreach ($multiLobSample['health_scenarios'] as $key => $scenario)
                                        <option value="{{ $key }}" @selected(old('health_scenario', $multiLobInput['health_scenario'] ?? 'fixed') === $key)>{{ $scenario['label'] }}</option>
                                    @endforeach
                                </select>
                            </label>
                        </div>
                        <div><button class="primary-button">Calculate combined estimate</button></div>
                    </form>
                    @isset($multiLobResult)
                        <div id="permit-multi-lob-result">
                            <x-permit-fee-breakdown :result="$multiLobResult" classification-name="Business permit fee estimate" :business-names="$multiLobSample['businesses']" />
                        </div>
                        <p id="permit-multi-lob-stale" hidden role="status">Inputs changed. Calculate again to update the estimate.</p>
                    @endisset
                </div>
                <div id="permit-micro-sample" @if ($showMultiLob) hidden @endif>
    @endif
    @if ($skus === [])
        <p>No active permit classifications are available. Add a permit classification to the catalogue to calculate an estimate.</p>
    @else
        <form id="permit-calculator-form" method="POST" action="{{ route('admin.permit-commissioning.fees.calculate', $sampleRoute) }}#fee-calculator" class="permit-admin__stack">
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
            @if ($guidedFeePreview ?? false)
                <input type="hidden" name="calculator_rules" value="{{ $calculatorInput['calculator_rules'] }}">
            @else
                <details id="permit-calculator-rules" @if ($errors->has('calculator_rules') || $errors->has('draft') || $errors->has('draft.*')) open @endif>
                    <summary class="cursor-pointer">Edit draft rules (advanced)</summary>
                    <label class="mt-3">Draft fee rules (JSON)
                        <textarea name="calculator_rules" rows="14" maxlength="64000">{{ old('calculator_rules', $calculatorInput['calculator_rules'] ?? $calculatorDefaults['calculator_rules']) }}</textarea>
                    </label>
                    <p class="permit-admin__muted">The sample schedule uses synthetic rates. Use a distinct key for each fee component, enter fees in centavos, and write area limits as decimal strings in square metres. Use null for an open upper limit. Add a charge_type, revenue_account, or receipt_group to describe a component and preview its accounting allocation.</p>
                </details>
            @endif
            <div class="flex flex-wrap items-center gap-3">
                <button class="primary-button">Calculate estimate</button>
                <a href="{{ route('admin.permit-commissioning.fees.edit', $sampleRoute) }}#fee-calculator">Reset sample</a>
            </div>
        </form>
    @endif
    @isset($calculatorResult)
        <div id="permit-calculator-result">
            <div class="permit-admin__stack">
                @php
                    $money = fn (int $minor) => '₱'.number_format(intdiv($minor, 100)).'.'.str_pad((string) ($minor % 100), 2, '0', STR_PAD_LEFT);
                    $sections = [
                        ($guidedFeePreview ?? false) ? 'Classifications in this draft' : 'Classifications in this sample' => array_intersect_key($calculatorCoverage, array_flip($configuredSkus)),
                        'All catalogue classifications' => $calculatorCoverage,
                    ];
                @endphp
                @foreach ($sections as $heading => $rows)
                    <details @if ($loop->first) open @endif>
                        <summary class="cursor-pointer">{{ $heading }} ({{ count($rows) }})</summary>
                        @if ($rows === [])
                            <p>This draft does not configure any catalogue classifications.</p>
                        @else
                            <div class="max-h-96 overflow-auto" tabindex="0" role="region" aria-label="{{ $heading }}">
                                <table class="w-full text-start">
                                    <thead>
                                        <tr>
                                            <th scope="col" class="p-2 text-start">Classification</th>
                                            <th scope="col" class="p-2 text-start">Treasury fee rule</th>
                                            <th scope="col" class="p-2 text-start">Preview result</th>
                                        </tr>
                                    </thead>
                                    @foreach ($classificationGroups as $group => $options)
                                        @php
                                            $groupRows = array_intersect_key($rows, $options);
                                        @endphp
                                        @continue($groupRows === [])
                                        <tbody>
                                        @unless ($loop->parent->first)
                                            <tr><th scope="rowgroup" colspan="3" class="p-2 text-start">{{ $group }}</th></tr>
                                        @endunless
                                        @foreach ($groupRows as $sku => $coverage)
                                            @php
                                                $source = $coverage['lines']['fee:treasury']['source'] ?? null;
                                                $feeRule = match (true) {
                                                    ! in_array($sku, $configuredSkus, true) => 'No fee rule in this draft',
                                                    $source === 'Municipality' => 'LGU-wide fee',
                                                    str_starts_with($source ?? '', 'Category: ') => 'Shared fee group',
                                                    str_starts_with($source ?? '', 'SKU: ') => 'Custom fee',
                                                    default => 'No Treasury fee in this draft',
                                                };
                                                $outcome = match ($coverage['status']) {
                                                    'complete' => $money($coverage['total_minor']).' estimated',
                                                    'review_required' => $money($coverage['known_subtotal_minor']).' known subtotal · Office review required',
                                                    'missing_input' => 'Needs a sample answer',
                                                    default => in_array($sku, $configuredSkus, true) ? 'Check draft rules' : 'Estimate unavailable',
                                                };
                                            @endphp
                                            <tr>
                                                <th scope="row" class="p-2 text-start">{{ $classificationNames[$sku] }}</th>
                                                <td class="p-2">{{ $feeRule }}</td>
                                                <td class="p-2">{{ $outcome }}</td>
                                            </tr>
                                        @endforeach
                                        </tbody>
                                    @endforeach
                                </table>
                            </div>
                        @endif
                    </details>
                @endforeach
                <x-permit-fee-breakdown :result="$calculatorResult" :classification-name="$classificationNames[$calculatorResult['sku']]" />
            </div>
        </div>
        <p id="permit-calculator-stale" hidden role="status">Inputs changed. Calculate again to update the estimate.</p>
    @endisset
    @unless ($guidedFeePreview ?? false)
                </div>
            </div>
        </details>
    @endunless
</section>

@push('scripts')
    <script>
        (() => {
            document.addEventListener('change', event => {
                if (event.target.id !== 'permit-estimate-sample') return;

                for (const sample of ['micro', 'bpls', 'multi-lob']) {
                    document.getElementById('permit-' + sample + '-sample').hidden = event.target.value !== sample;
                }
            });

            document.addEventListener('input', event => {
                if (event.target.form?.id !== 'permit-multi-lob-form') return;

                const result = document.getElementById('permit-multi-lob-result');
                if (result) {
                    result.hidden = true;
                    document.getElementById('permit-multi-lob-stale').hidden = false;
                }
            });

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
