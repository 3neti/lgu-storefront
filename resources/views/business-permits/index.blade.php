@push('styles')<link rel="stylesheet" href="{{ asset('themes/municipal-storefront.css') }}">@endpush
<x-shop::layouts :has-header="false" :has-feature="false" :has-footer="false">
    <x-slot:title>My applications | Municipal services</x-slot:title>
    <div class="civic-site"><header class="civic-header"><a class="civic-brand" href="{{ route('shop.home.index') }}"><span class="civic-mark">▦</span><span>Municipal<span>Services</span><small>YOUR LOCAL GOVERNMENT ONLINE</small></span></a><nav aria-label="Main navigation"><a href="{{ route('shop.home.index') }}#fee-catalogue">Fee catalogue</a><a href="{{ route('business-permits.inbox') }}">Permit inbox @if ($unread) ({{ $unread }} unread) @endif</a><form method="post" action="{{ route('shop.customer.session.destroy') }}">@csrf @method('DELETE')<button type="submit">Sign out</button></form></nav></header>
    <div class="civic-detail"><div class="civic-container civic-application"><a class="civic-detail__back" href="{{ route('shop.home.index') }}#fee-catalogue">← Fee catalogue</a><span class="civic-label">MUNICIPAL SERVICES</span><h1>My applications</h1><p class="civic-application__intro">Your business permit applications appear here.</p>
        @if (session('status'))<p class="civic-application__success" role="status">{{ session('status') }}</p>@endif
        <section class="civic-application__form" aria-label="Business permit services">
            <h2>Business permit services</h2>
            <p><a class="civic-button" href="{{ route('business-permits.start') }}">New Business Permit →</a></p>
            @if (app(\App\Domain\BusinessPermits\ExcavationPermits::class)->selected())
                <p><a class="civic-button" href="{{ route('excavation-permits.start') }}">Excavation Permit →</a></p>
            @endif
            @if (app(\App\Domain\BusinessPermits\BuildingPermits::class)->selected())
                <p><a class="civic-button" href="{{ route('building-permits.start') }}">Building Permit →</a></p>
            @endif
            <h3>Renew Business Permit</h3>
            @if (app(\App\Domain\BusinessPermits\PermitRenewals::class)->enabled())
                <p>Open your released permit and choose Renew this permit to review your business details and declare gross receipts.</p>
            @else
                <p>Online renewals are unavailable. Contact your municipal business permits and licensing office to renew an existing permit.</p>
            @endif
        </section>
        @if ($priorPermits->isNotEmpty())
            <section class="civic-application__form" aria-label="Imported prior permits">
                <h2>Imported prior permits</h2>
                @foreach ($priorPermits as $prior)
                    <form method="POST" action="{{ route('business-permits.prior.renew', $prior->id) }}">
                        @csrf
                        <p><strong>{{ json_decode($prior->details, true)['business_name'] }}</strong> · Permit {{ $prior->permit_number }} · Valid until {{ $prior->valid_until }}</p>
                        <button type="submit" class="civic-button">Renew this permit</button>
                    </form>
                @endforeach
            </section>
        @endif
        @forelse ($applications as $application)
            <a class="civic-application__item" href="{{ route('business-permits.edit', $application) }}"><span><strong>{{ $application->business_name ?: 'Untitled application' }}</strong><small>{{ $application->fee_name }}</small><small>{{ $application->isRenewal() ? 'Renewal · ' : '' }}{{ $application->status->label() }}</small></span><span>View →</span></a>
        @empty
            <div class="civic-application__form"><h2>No applications yet</h2><p>Choose a fee classification to start your first draft.</p><a class="civic-button" href="{{ route('shop.home.index') }}#fee-catalogue">Browse fee catalogue →</a></div>
        @endforelse
    </div></div></div>
</x-shop::layouts>
