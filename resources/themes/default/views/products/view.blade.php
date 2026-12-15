@if (str_starts_with($product->sku, 'MAYOR-'))
    @php
        $parts = explode(': ', str_replace('Mayor’s Permit Fee — ', '', $product->name), 2);
        $classification = $parts[0];
        $feeOption = $parts[1] ?? $classification;
        $questionSelection = app(\App\Domain\BusinessPermits\PermitQuestionRevisions::class)->selectionForSku($product->sku);
    @endphp

    @push('styles')
        <link rel="stylesheet" href="{{ asset('themes/municipal-storefront.css') }}">
    @endpush

    <x-shop::layouts :has-header="false" :has-feature="false" :has-footer="false">
        <x-slot:title>{{ $product->name }} | Municipal services</x-slot:title>

        <div class="civic-site">
            <header class="civic-header">
                <a class="civic-brand" href="{{ route('shop.home.index') }}" aria-label="Municipal services home"><span class="civic-mark">▦</span><span>Municipal<span>Services</span><small>YOUR LOCAL GOVERNMENT ONLINE</small></span></a>
                <nav aria-label="Main navigation"><a href="{{ route('shop.home.index') }}">Services</a><a href="{{ route('shop.home.index') }}#fee-catalogue">Fee catalogue</a><a href="{{ route('shop.home.index') }}#how-it-works">How it works</a></nav>
                <a class="civic-account" href="{{ route('shop.customer.session.index') }}">My account <span>↗</span></a>
            </header>

            <main class="civic-detail">
                <div class="civic-container">
                    <a class="civic-detail__back" href="{{ route('shop.home.index') }}#fee-catalogue">← Back to fee catalogue</a>
                    <div class="civic-detail__grid">
                        <section class="civic-detail__main">
                            <span class="civic-label">MUNICIPAL SERVICES / MAYOR’S PERMIT</span>
                            <h1>{{ $feeOption }}</h1>
                            <p class="civic-detail__lead">Mayor’s Permit fee</p>
                            <div class="civic-detail__classification"><span>BUSINESS CLASSIFICATION</span><strong>{{ $classification }}</strong>@if (count($parts) > 1)<p>{{ $feeOption }}</p>@endif</div>
                            <h2>About this fee</h2>
                            <p class="civic-detail__description">{{ strip_tags($product->description) }}</p>
                            @if ($questionSelection)
                                <form method="post" action="{{ route('business-permits.configure') }}" class="civic-application__form">
                                    @csrf
                                    <input type="hidden" name="sku" value="{{ $product->sku }}">
                                    <input type="hidden" name="revision" value="{{ $questionSelection['id'] }}">
                                    <h2>Application questions</h2>
                                    @foreach ($errors->all() as $message)
                                        <p role="alert">{{ $message }}</p>
                                    @endforeach
                                    @foreach ($questionSelection['questions'] as $key => $question)
                                        <label for="permit-answer-{{ $key }}">
                                            {{ $question['label'] }} @if ($question['units']) ({{ $question['units'] }}) @endif
                                            <small>{{ $question['required'] ? 'Required' : 'Optional' }} · {{ $question['scope'] === 'application' ? 'Once per application' : 'Per line of business' }}</small>
                                        </label>
                                        @if (in_array($question['type'], ['boolean', 'choice'], true))
                                            <select id="permit-answer-{{ $key }}" name="answers[{{ $key }}]" @required($question['required'])>
                                                <option value="">Select an answer</option>
                                                @foreach ($question['type'] === 'boolean' ? ['yes', 'no'] : $question['choices'] as $choice)
                                                    <option value="{{ $choice }}" @selected(old('answers.'.$key) === $choice)>{{ $question['type'] === 'boolean' ? ucfirst($choice) : $choice }}</option>
                                                @endforeach
                                            </select>
                                        @else
                                            <input id="permit-answer-{{ $key }}" name="answers[{{ $key }}]" type="number"
                                                step="{{ $question['precision'] ? '0.'.str_repeat('0', $question['precision'] - 1).'1' : '1' }}"
                                                @if ($question['minimum'] !== null) min="{{ $question['minimum'] }}" @endif
                                                @if ($question['maximum'] !== null) max="{{ $question['maximum'] }}" @endif
                                                value="{{ old('answers.'.$key) }}" @required($question['required'])>
                                        @endif
                                        @if ($question['help'])<p>{{ $question['help'] }}</p>@endif
                                    @endforeach
                                    <button class="civic-button" type="submit">Continue application <span>→</span></button>
                                </form>
                            @endif
                            <div class="civic-notice"><span>i</span><p><strong>Confirm with the issuing office</strong> The office will determine the correct classification, current rate and requirements for your application. This amount is not a complete assessment.</p></div>
                        </section>
                        <aside class="civic-fee-card" aria-label="Fee information">
                            <span class="civic-label">FEE AT A GLANCE</span>
                            <p>Annual Mayor’s Permit fee</p>
                            <strong class="civic-fee-card__amount">{{ core()->formatPrice((float) $product->price) }}</strong>
                            <div class="civic-fee-card__rule"></div>
                            <div class="civic-fee-card__info"><span>Classification</span><strong>{{ $classification }}</strong></div>
                            @if (count($parts) > 1)<div class="civic-fee-card__info"><span>Fee option</span><strong>{{ $feeOption }}</strong></div>@endif
                            <p class="civic-fee-card__note">For reference only. The issuing office will confirm the amount.</p>
                            @unless ($questionSelection)
                            <a class="civic-button" href="{{ route('business-permits.create', ['fee' => $product->sku]) }}">Start an application <span>↗</span></a>
                            <p class="civic-fee-card__note">Sign in to prepare and submit an application for review. Payment is not yet available.</p>
                            @endunless
                            <a class="civic-button" href="{{ route('shop.home.index') }}#fee-catalogue">Browse other classifications <span>↗</span></a>
                        </aside>
                    </div>
                </div>
            </main>
            <footer class="civic-footer"><div class="civic-container"><div><strong>Municipal Services</strong><p>Helping businesses find their next step.</p></div><span>Information for review · Confirm with your local government</span></div></footer>
        </div>
    </x-shop::layouts>
@else
    @include('bagisto-shop-original::view', ['product' => $product])
@endif
