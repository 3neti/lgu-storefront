@push('styles')<link rel="stylesheet" href="{{ asset('themes/municipal-storefront.css') }}">@endpush
<x-shop::layouts :has-header="false" :has-feature="false" :has-footer="false">
    <x-slot:title>Permit verification | Municipal services</x-slot:title>
    <div class="civic-site"><header class="civic-header"><a class="civic-brand" href="{{ route('shop.home.index') }}"><span class="civic-mark">▦</span><span>Municipal<span>Services</span><small>PERMIT VERIFICATION</small></span></a></header>
        <main class="civic-detail"><div class="civic-container civic-application"><span class="civic-label">PUBLIC VERIFICATION</span><h1>Business permit record</h1><p class="civic-application__intro">A matching permit was issued and recorded as released.</p>
            <div class="civic-fee-card"><span class="civic-label">RECORDED DATE RANGE</span><h2>{{ match ($permit['date_status']) { 'within_dates' => 'Within recorded dates', 'not_yet_started' => 'Validity has not started', default => 'Recorded validity has ended' } }}</h2>
                <p>This result compares today with the recorded dates. It does not check revocation, other municipal conditions, or the handwritten signature.</p>
                <div class="civic-fee-card__rule"></div><p><strong>Business:</strong> {{ $permit['business_name'] }}</p><p><strong>Classification:</strong> {{ $permit['classification'] }}</p><p><strong>Municipality:</strong> {{ $permit['municipality'] }}</p><p><strong>Permit number:</strong> {{ $permit['permit_number'] }}</p><p><strong>Issued:</strong> {{ $permit['issued_on'] }}</p><p><strong>Recorded validity:</strong> {{ $permit['valid_from'] }} to {{ $permit['valid_until'] }}</p>
                @isset($permit['prior_permit_number'])
                    <p><strong>Prior permit number:</strong> {{ $permit['prior_permit_number'] }}</p>
                @endisset
            </div>
        </div></main>
    </div>
</x-shop::layouts>
