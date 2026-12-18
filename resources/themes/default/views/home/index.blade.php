@push('styles')
    <link rel="stylesheet" href="{{ asset('themes/municipal-storefront.css') }}">
@endpush

<x-shop::layouts :has-header="false" :has-feature="false" :has-footer="false">
    <x-slot:title>Municipal services | Business permits</x-slot:title>

    <div class="civic-site">
        <header class="civic-header">
            <a class="civic-brand" href="{{ route('shop.home.index') }}" aria-label="Municipal services home"><span class="civic-mark">▦</span><span>Municipal<span>Services</span><small>YOUR LOCAL GOVERNMENT ONLINE</small></span></a>
            <nav aria-label="Main navigation"><a class="current" href="{{ route('shop.home.index') }}">Services</a><a href="#fee-catalogue">Fee reference</a><a href="#how-it-works">How it works</a></nav>
            <a class="civic-account" href="{{ route('business-permits.index') }}">My applications <span>↗</span></a>
        </header>

        <section class="civic-hero">
            <div class="civic-container civic-hero__inner">
                <div class="civic-hero__copy"><span class="civic-kicker"><span></span> MUNICIPAL SERVICES, MADE CLEARER</span><h1>Every business starts<br>with a <em>next step.</em></h1><p>Apply for a new business permit. Select the activities you plan to carry out and review what you need to submit.</p><div class="civic-actions"><a class="civic-button" href="{{ route('business-permits.start') }}">New Business Permit <span>↗</span></a>
                    @if (app(\App\Domain\BusinessPermits\BuildingPermits::class)->selected())<a class="civic-button" href="{{ route('building-permits.start') }}">Building Permit <span>↗</span></a>@endif
                    @if (app(\App\Domain\BusinessPermits\ExcavationPermits::class)->selected())<a class="civic-button" href="{{ route('excavation-permits.start') }}">Excavation Permit <span>↗</span></a>@endif
                    <a class="civic-text-link" href="#how-it-works">How it works <span>→</span></a></div><div class="civic-hero__foot"><span>✓</span> Clear information for businesses and communities</div></div>
                <div class="civic-art" aria-hidden="true"><div class="civic-art__halo"></div><div class="civic-art__paper"><div class="civic-art__top"><span>▦</span><small>MUNICIPAL SERVICES<br><b>Business permitting</b></small></div><div class="civic-art__rule"></div><strong>Mayor’s Permit</strong><p>Business classification & annual fees</p><div class="civic-art__line"></div><div class="civic-art__line short"></div><div class="civic-art__line shorter"></div><div class="civic-art__stamp">✓</div></div><div class="civic-art__float"><span>✦</span><div><strong>Here to help</strong><small>Information at a glance</small></div></div><div class="civic-art__spark">✳</div></div>
            </div>
        </section>

        <section class="civic-container civic-intro" id="how-it-works">
            <div><h2>How to apply</h2><p>Start a new business permit application, then select the activities you plan to carry out.</p></div>
            <div class="civic-steps">
                <div><span>01</span><strong>Choose your activities</strong><small>Answer the questions for your business and premises.</small></div>
                <div><span>02</span><strong>Submit your application</strong><small>Sign in to complete the details, review, and sign.</small></div>
                <div><span>03</span><strong>Review your assessment</strong><small>Check My Applications for the amount due and next steps.</small></div>
            </div>
        </section>

        <section class="civic-catalogue" id="fee-catalogue"><div class="civic-container"><div class="civic-catalogue__header"><div><span class="civic-label">MAYOR’S PERMIT</span><h2>Find your business classification.</h2><p>Choose a category to see its annual permit fee options.</p></div><span class="civic-count">{{ $permitGroups->count() }} classifications</span></div>
            <div class="civic-notice"><span>i</span><p><strong>Before you proceed</strong> Fees shown are transcribed from the supplied schedule. Confirm the current rate, effective date and the correct classification with the issuing office. Some source rows require interpretation.</p></div>
            @if ($permitGroups->isEmpty())
                <div class="civic-empty">No permit fees are available in this catalogue yet.</div>
            @else
                <div class="civic-groups">
                    @foreach ($permitGroups as $group => $items)
                        <details class="civic-group"><summary><span class="civic-group__icon">▦</span><span class="civic-group__name"><strong>{{ $group }}</strong><small>{{ $items->count() }} fee {{ $items->count() === 1 ? 'option' : 'options' }}</small></span><span class="civic-group__range">{{ core()->formatPrice((float) $items->min('price')) }}{{ $items->min('price') != $items->max('price') ? ' – '.core()->formatPrice((float) $items->max('price')) : '' }}</span><span class="civic-group__chevron">⌄</span></summary><div class="civic-group__body">@foreach ($items as $item)<a href="{{ route('shop.product_or_category.index', $item->url_key) }}"><span>{{ str_contains($item->name, ': ') ? explode(': ', $item->name, 2)[1] : $item->name }}</span><strong>{{ core()->formatPrice((float) $item->price) }}</strong><span aria-hidden="true">↗</span></a>@endforeach</div></details>
                    @endforeach
                </div>
            @endif
            <p class="civic-catalogue__note">The listed amounts are annual permit fees. Your approved assessment shows the total due.</p>
        </div></section>
        <footer class="civic-footer"><div class="civic-container"><div><strong>Municipal Services</strong><p>Helping businesses find their next step.</p></div><span>Information for review · Confirm with your local government</span></div></footer>
    </div>
</x-shop::layouts>
