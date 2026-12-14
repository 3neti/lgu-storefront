<x-admin::layouts>
    <x-slot:title>Fee rules editor</x-slot:title>
    <div class="permit-admin">
        @include('business-permits.admin-nav')
        <div class="permit-admin__heading">
            <div>
                <a class="permit-admin__back" href="{{ route('admin.permit-commissioning.show') }}">← Permit Workflow</a>
                <h1>Fee rules editor</h1>
                <p>Set the municipality fee, category charges, and exceptions for up to two pilot classifications.</p>
            </div>
        </div>
        @if (session('status'))
            <p class="permit-admin__notice permit-admin__notice--success" role="status">{{ session('status') }}</p>
        @endif
        @if ($errors->any())
            <ul class="permit-admin__notice permit-admin__notice--error" role="alert">
                @foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach
            </ul>
        @endif
        @include('business-permits.fee-calculator')
        <form method="POST" action="{{ route('admin.permit-commissioning.fees.review') }}" class="permit-admin__stack">
            @csrf
            <section class="permit-admin__card permit-admin__stack">
                <h2>Municipality default</h2>
                <div class="permit-admin__fields">
                    <label>Municipality key
                        <input name="municipality" required maxlength="64" list="fee-municipalities" value="{{ old('municipality', $defaults['municipality'] ?? ($municipalities->count() === 1 ? $municipalities->first() : '')) }}">
                    </label>
                    <datalist id="fee-municipalities">
                        @foreach ($municipalities as $key)<option value="{{ $key }}"></option>@endforeach
                    </datalist>
                    <label>Fee authority reference
                        <input name="authority" required maxlength="120" value="{{ old('authority', $defaults['authority'] ?? '') }}">
                    </label>
                    <label>Treasury fee outcome
                        <select name="treasury_outcome" required>
                            <option value="fixed" @selected(old('treasury_outcome', $defaults['treasury_outcome'] ?? 'fixed') === 'fixed')>Fixed fee</option>
                            <option value="no_charge" @selected(old('treasury_outcome', $defaults['treasury_outcome'] ?? '') === 'no_charge')>No charge</option>
                        </select>
                    </label>
                    <label>Treasury fixed fee (PHP)
                        <input name="treasury_fee" inputmode="decimal" value="{{ old('treasury_fee', $defaults['treasury_fee'] ?? '') }}" placeholder="0.00">
                    </label>
                </div>
            </section>

            <section class="permit-admin__card permit-admin__stack">
                <h2>Commissioning category</h2>
                <p class="permit-admin__muted">Both classifications use this category regardless of where they appear in the storefront.</p>
                <div class="permit-admin__fields">
                    <label>Category key
                        <input name="category" value="{{ old('category', $defaults['category'] ?? '') }}" required maxlength="64" placeholder="manufacturing">
                    </label>
                    <label>Engineering fee outcome
                        <select name="engineering_outcome" required>
                            @foreach (['inherit' => 'No category fee rule', 'fixed' => 'Fixed fee', 'no_charge' => 'No charge'] as $value => $label)
                                <option value="{{ $value }}" @selected(old('engineering_outcome', $defaults['engineering_outcome'] ?? 'inherit') === $value)>{{ $label }}</option>
                            @endforeach
                        </select>
                    </label>
                    <label>Engineering fixed fee (PHP)
                        <input name="engineering_fee" inputmode="decimal" value="{{ old('engineering_fee', $defaults['engineering_fee'] ?? '') }}" placeholder="0.00">
                    </label>
                </div>
            </section>

            @foreach ([0, 1] as $index)
                <section class="permit-admin__card permit-admin__stack">
                    <h2>{{ $index === 0 ? 'First classification' : 'Second classification (optional)' }}</h2>
                    <div class="permit-admin__fields">
                        <label>Catalogue SKU
                            <select name="classifications[{{ $index }}][sku]" @required($index === 0)>
                                <option value="">Choose a classification</option>
                                @foreach ($skus as $sku)
                                    <option value="{{ $sku }}" @selected(old("classifications.$index.sku", $defaults['classifications'][$index]['sku'] ?? '') === $sku)>{{ $sku }}</option>
                                @endforeach
                            </select>
                        </label>
                        <label>Treasury override
                            <select name="classifications[{{ $index }}][outcome]" required>
                                @foreach (['inherit' => 'Use municipality default', 'fixed' => 'Fixed fee', 'no_charge' => 'No charge'] as $value => $label)
                                    <option value="{{ $value }}" @selected(old("classifications.$index.outcome", $defaults['classifications'][$index]['outcome'] ?? 'inherit') === $value)>{{ $label }}</option>
                                @endforeach
                            </select>
                        </label>
                        <label>Override fixed fee (PHP)
                            <input name="classifications[{{ $index }}][fee]" inputmode="decimal" value="{{ old("classifications.$index.fee", $defaults['classifications'][$index]['fee'] ?? '') }}" placeholder="0.00">
                        </label>
                    </div>
                    <input type="hidden" name="classifications[{{ $index }}][site_visit]" value="0">
                    <label class="permit-admin__check">
                        <input name="classifications[{{ $index }}][site_visit]" type="checkbox" value="1" @checked(old("classifications.$index.site_visit", $defaults['classifications'][$index]['site_visit'] ?? false))>
                        Require an Engineering site visit when premises are altered
                    </label>
                </section>
            @endforeach
            <div class="flex flex-wrap items-center gap-3">
                <button class="primary-button">Preview fee rules</button>
                @if (bouncer()->hasPermission('catalog.products'))
                    <a class="permit-admin__master" href="{{ route('admin.catalog.products.index') }}">Manage catalogue products</a>
                @endif
                @if (bouncer()->hasPermission('permit-maintenance'))
                    <a class="permit-admin__master" href="{{ route('admin.permit-maintenance.offices') }}">Manage offices</a>
                @endif
            </div>
        </form>
    </div>
</x-admin::layouts>
