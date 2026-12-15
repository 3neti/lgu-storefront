<x-admin::layouts>
    <x-slot:title>Fee rules editor</x-slot:title>
    <div class="permit-admin">
        @include('business-permits.admin-nav')
        <div class="permit-admin__heading">
            <div>
                <a class="permit-admin__back" href="{{ route('admin.permit-commissioning.show') }}">← Permit Workflow</a>
                <h1>Fee rules editor</h1>
                <p>Set the fees applicants should pay for each selected permit classification.</p>
                <a class="permit-admin__back" href="#fee-calculator">Jump to fee preview ↓</a>
            </div>
        </div>
        <p class="permit-admin__notice">
            Start with the approved fee source. Set the charges and exceptions, then preview the results before publishing.
            Publishing saves a revision for commissioning. The current checkout policy stays in effect.
        </p>
        @if (session('status'))
            <p class="permit-admin__notice permit-admin__notice--success" role="status">{{ session('status') }}</p>
        @endif
        @if ($errors->any())
            <ul class="permit-admin__notice permit-admin__notice--error" role="alert">
                @foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach
            </ul>
        @endif

        <form id="permit-fee-settings" method="POST" action="{{ route('admin.permit-commissioning.fees.review') }}#fee-calculator" class="permit-admin__stack">
            @csrf
            <section class="permit-admin__card permit-admin__stack">
                <h2>1. LGU-wide fee rules</h2>
                <p class="permit-admin__muted">Enter the ordinance, section, or schedule that authorizes these fees. Set the Treasury fee that the selected classifications will use by default.</p>
                <div class="permit-admin__fields">
                    @if ($municipalities->count() === 1)
                        <div>
                            <div class="text-sm font-semibold">Configured LGU</div>
                            <p>{{ Str::headline($municipalities->first()) }}</p>
                            <input type="hidden" name="municipality" value="{{ $municipalities->first() }}">
                        </div>
                    @elseif ($municipalities->count() > 1)
                        <label>LGU commissioning setup
                            <select name="municipality" required>
                                <option value="">Choose a commissioning setup</option>
                                @foreach ($municipalities as $key)
                                    <option value="{{ $key }}" @selected(old('municipality', $defaults['municipality'] ?? '') === $key)>{{ Str::headline($key) }}</option>
                                @endforeach
                            </select>
                        </label>
                    @endif
                    <label>Approved fee source
                        <input name="authority" required maxlength="120" value="{{ old('authority', $defaults['authority'] ?? '') }}" placeholder="e.g. Revenue Code Ordinance No. 2025-04, Schedule B">
                    </label>
                    <label>Treasury fee
                        <select name="treasury_outcome" data-amount="treasury-amount" required>
                            <option value="fixed" @selected(old('treasury_outcome', $defaults['treasury_outcome'] ?? 'fixed') === 'fixed')>Charge a fixed fee</option>
                            <option value="no_charge" @selected(old('treasury_outcome', $defaults['treasury_outcome'] ?? '') === 'no_charge')>No charge</option>
                        </select>
                    </label>
                    <div id="treasury-amount">
                        <label>Treasury amount (PHP)
                            <input name="treasury_fee" inputmode="decimal" value="{{ old('treasury_fee', $defaults['treasury_fee'] ?? '') }}" placeholder="0.00">
                        </label>
                    </div>
                </div>
                @if ($municipalities->isEmpty())
                    <p class="permit-admin__notice">Set up an active office for this LGU before creating fee rules.
                        @if (bouncer()->hasPermission('permit-maintenance'))
                            <a href="{{ route('admin.permit-maintenance.offices') }}">Manage offices</a>
                        @endif
                    </p>
                @endif
            </section>

            <section class="permit-admin__card permit-admin__stack">
                <h2>2. Shared fee rules</h2>
                <p class="permit-admin__muted">Name the fee group and set a shared Engineering charge. Choose No charge for a zero fee, or No shared Engineering rule to leave Engineering charges out of this draft.</p>
                <div class="permit-admin__fields">
                    <label>Fee group name
                        <input name="category" value="{{ old('category', $defaults['category'] ?? '') }}" required maxlength="64" placeholder="e.g. Manufacturing">
                    </label>
                    <label>Shared Engineering fee
                        <select name="engineering_outcome" data-amount="engineering-amount" required>
                            @foreach (['inherit' => 'No shared Engineering rule', 'fixed' => 'Charge a fixed fee', 'no_charge' => 'No charge'] as $value => $label)
                                <option value="{{ $value }}" @selected(old('engineering_outcome', $defaults['engineering_outcome'] ?? 'inherit') === $value)>{{ $label }}</option>
                            @endforeach
                        </select>
                    </label>
                    <div id="engineering-amount">
                        <label>Engineering amount (PHP)
                            <input name="engineering_fee" inputmode="decimal" value="{{ old('engineering_fee', $defaults['engineering_fee'] ?? '') }}" placeholder="0.00">
                        </label>
                    </div>
                </div>
            </section>

            <section class="permit-admin__card permit-admin__stack">
                <h2>3. Classifications and exceptions</h2>
                <p class="permit-admin__muted">Choose the classifications this draft covers. Keep the LGU-wide Treasury fee or set a custom fee. Require a site visit separately when applicable, even when Engineering charges nothing.</p>
                @foreach ([0, 1] as $index)
                    @if ($index === 1)
                        <details @if (old('classifications.1.sku', $defaults['classifications'][1]['sku'] ?? null) || $errors->has('classifications.1.*')) open @endif>
                            <summary class="cursor-pointer">Add another classification <span class="permit-admin__muted">(up to two per revision)</span></summary>
                    @endif
                    <div class="permit-admin__stack">
                        <div class="permit-admin__fields">
                            <label>{{ $index === 0 ? 'Permit classification' : 'Second permit classification' }}
                                <select name="classifications[{{ $index }}][sku]" @required($index === 0)>
                                    <option value="">Choose a classification</option>
                                    @foreach ($classificationGroups as $group => $options)
                                        <optgroup label="{{ $group }}">
                                            @foreach ($options as $sku => $name)
                                                <option value="{{ $sku }}" @selected(old("classifications.$index.sku", $defaults['classifications'][$index]['sku'] ?? '') === $sku)>{{ $name }} · {{ $group }}</option>
                                            @endforeach
                                        </optgroup>
                                    @endforeach
                                </select>
                            </label>
                            <label>Treasury fee for this classification
                                <select name="classifications[{{ $index }}][outcome]" data-amount="classification-amount-{{ $index }}" required>
                                    @foreach (['inherit' => 'Use LGU-wide fee', 'fixed' => 'Set a different fee', 'no_charge' => 'No charge'] as $value => $label)
                                        <option value="{{ $value }}" @selected(old("classifications.$index.outcome", $defaults['classifications'][$index]['outcome'] ?? 'inherit') === $value)>{{ $label }}</option>
                                    @endforeach
                                </select>
                            </label>
                            <div id="classification-amount-{{ $index }}">
                                <label>Custom Treasury amount (PHP)
                                    <input name="classifications[{{ $index }}][fee]" inputmode="decimal" value="{{ old("classifications.$index.fee", $defaults['classifications'][$index]['fee'] ?? '') }}" placeholder="0.00">
                                </label>
                            </div>
                        </div>
                        <input type="hidden" name="classifications[{{ $index }}][site_visit]" value="0">
                        <label class="permit-admin__check">
                            <input name="classifications[{{ $index }}][site_visit]" type="checkbox" value="1" @checked(old("classifications.$index.site_visit", $defaults['classifications'][$index]['site_visit'] ?? false))>
                            Require an Engineering site visit when premises are altered
                        </label>
                    </div>
                    @if ($index === 1)
                        </details>
                    @endif
                @endforeach
            </section>
            <div class="flex flex-wrap items-center gap-3">
                <button class="primary-button" name="intent" value="preview" @disabled($municipalities->isEmpty() || $skus === [])>Preview fee rules</button>
                @if (bouncer()->hasPermission('catalog.products'))
                    <a class="permit-admin__master" href="{{ route('admin.catalog.products.index') }}">Manage catalogue products</a>
                @endif
            </div>
        </form>

        @include('business-permits.fee-calculator')

        @if ($guidedFeePreview ?? false)
            <div class="permit-admin__stack">
                <p class="permit-admin__muted">Check the fee lines and any required office work. On the review screen, confirm the approved source and what changes when premises are altered.</p>
                <div class="flex flex-wrap items-center gap-3">
                    <button class="primary-button" form="permit-fee-settings" name="intent" value="review">Review for publication</button>
                    <a href="#permit-fee-settings">Back to fee settings</a>
                </div>
            </div>
        @endif
    </div>

    @push('scripts')
        <script>
            document.querySelectorAll('#permit-fee-settings select[data-amount]').forEach(select => {
                const field = document.getElementById(select.dataset.amount);
                const input = field.querySelector('input');
                const update = () => {
                    const fixed = select.value === 'fixed';
                    field.hidden = !fixed;
                    input.disabled = !fixed;
                    input.required = fixed;
                };
                select.addEventListener('change', update);
                update();
            });
        </script>
    @endpush
</x-admin::layouts>
