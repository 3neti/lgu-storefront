@push('styles')
    <link rel="stylesheet" href="{{ asset('themes/municipal-storefront.css') }}">
@endpush
<x-shop::layouts :has-header="false" :has-feature="false" :has-footer="false">
    <x-slot:title>Business permit application | Municipal services</x-slot:title>
    <div class="civic-site">
        <header class="civic-header"><a class="civic-brand" href="{{ route('shop.home.index') }}"><span class="civic-mark">▦</span><span>Municipal<span>Services</span><small>YOUR LOCAL GOVERNMENT ONLINE</small></span></a><nav aria-label="Main navigation"><a href="{{ route('shop.home.index') }}#fee-catalogue">Fee catalogue</a><a href="{{ route('business-permits.index') }}">My applications</a></nav></header>
        <div class="civic-detail"><div class="civic-container civic-application">
            <a class="civic-detail__back" href="{{ route('business-permits.index') }}">← My applications</a>
            <span class="civic-label">BUSINESS PERMIT APPLICATION · DRAFT</span>
            <h1>{{ $application->exists ? 'Continue your application' : 'Start your application' }}</h1>
            <p class="civic-application__intro">Add the details you have and save your draft. You can return to it later.</p>
            @if (session('status'))<div class="civic-application__success" role="status">{{ session('status') }}</div>@endif
            @if ($errors->any())<div class="civic-application__error" role="alert">Please check the highlighted fields and try again.</div>@endif
            <div class="civic-application__grid">
                <form method="POST" action="{{ $application->exists ? route('business-permits.update', $application) : route('business-permits.store') }}" class="civic-application__form">
                    @csrf
                    @if ($application->exists) @method('PUT') @else <input type="hidden" name="fee" value="{{ $product->sku }}"> @endif
                    <h2>Business details</h2><p>All fields can be completed later.</p>
                    @foreach (['business_name' => 'Business name', 'owner_name' => 'Business owner or authorized representative', 'business_address' => 'Business address', 'nature_of_business' => 'Nature of business', 'contact_number' => 'Contact number'] as $field => $label)
                        <label for="{{ $field }}">{{ $label }}</label>
                        <input id="{{ $field }}" name="{{ $field }}" value="{{ old($field, $application->$field) }}" maxlength="255" @error($field) aria-invalid="true" aria-describedby="{{ $field }}-error" @enderror>
                        @error($field)<span class="civic-application__field-error" id="{{ $field }}-error">{{ $message }}</span>@enderror
                    @endforeach
                    <button class="civic-button" type="submit">Save draft <span>→</span></button>
                </form>
                <aside class="civic-fee-card"><span class="civic-label">SELECTED FEE CLASSIFICATION</span><div class="civic-fee-card__info"><strong>{{ $application->fee_name ?? $product->name }}</strong></div><p class="civic-fee-card__note">This selection is a starting point, not an assessment. The issuing office will confirm the classification and fees.</p><div class="civic-fee-card__rule"></div><div class="civic-fee-card__info"><span>APPLICATION STATUS</span><strong>Draft · Not submitted</strong></div><p class="civic-fee-card__note">Submission, review and payment are not yet available.</p></aside>
            </div>
        </div></div>
    </div>
</x-shop::layouts>
