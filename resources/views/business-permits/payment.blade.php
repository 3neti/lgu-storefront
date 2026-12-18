@push('styles')<link rel="stylesheet" href="{{ asset('themes/municipal-storefront.css') }}">@endpush
<x-shop::layouts :has-header="false" :has-feature="false" :has-footer="false">
    <x-slot:title>Permit payment | Municipal services</x-slot:title>
    <div class="civic-site"><header class="civic-header"><a class="civic-brand" href="{{ route('shop.home.index') }}"><span class="civic-mark">▦</span><span>Municipal<span>Services</span><small>YOUR LOCAL GOVERNMENT ONLINE</small></span></a><nav><a href="{{ route('business-permits.index') }}">My applications</a></nav></header>
        <div class="civic-detail"><div class="civic-container civic-application"><a class="civic-detail__back" href="{{ route('business-permits.edit', $payment->application_id) }}">← Back to application</a><span class="civic-label">BUSINESS PERMIT</span><h1>Payment request</h1>
            @if (session('status'))<div class="civic-application__success" role="status">{{ session('status') }}</div>@endif
            @if ($errors->any())<div class="civic-application__error" role="alert">@foreach ($errors->all() as $error)<p>{{ $error }}</p>@endforeach</div>@endif
            @if ($simulated ?? false)<p role="status" class="civic-application__success">Development simulation. No money will be collected.</p>@endif
            <section class="civic-application__form" aria-labelledby="assessment-summary">
                <h2 id="assessment-summary">Review your approved assessment</h2>
                <p>{{ $assessmentDetails['fee_name'] }}</p>
                <dl>
                    @foreach ($assessmentDetails['lines'] as $charge)
                        <div class="civic-fee-card__info"><dt>{{ $charge['description'] }}</dt><dd>₱{{ $charge['amount'] }}</dd></div>
                    @endforeach
                </dl>
            </section>
            @if ($order ?? null)
                <a class="civic-detail__back" href="{{ route('shop.customers.account.orders.view', $order->id) }}">View Bagisto order</a>
                @if ($payment->status === 'provider_confirmed' && ! $order->invoices()->exists())
                    <form method="POST" action="{{ route('business-permits.payment.check', $payment->id) }}">
                        @csrf
                        <button class="civic-button" type="submit">Retry invoice</button>
                    </form>
                @endif
            @endif
            <div class="civic-fee-card"><span class="civic-label">APPROVED ASSESSMENT</span><p>Amount</p><strong class="civic-fee-card__amount">₱{{ intdiv($payment->amount_minor, 100) }}.{{ str_pad((string) ($payment->amount_minor % 100), 2, '0', STR_PAD_LEFT) }}</strong>
                @if ($payment->status === 'ready')<p class="civic-fee-card__note">{{ $enabled ? 'Generate QR Ph payment instructions when ready.' : 'Online payment is not configured yet.' }}</p>@if ($enabled)<form method="POST" action="{{ route('business-permits.payment.initiate', $payment->id) }}">@csrf<button class="civic-button" type="submit">Generate QR Ph →</button></form>@endif
                @elseif ($payment->status === 'closed_unpaid')<p class="civic-fee-card__note">The original QR Ph request was closed unpaid. Wait for the municipality to return your {{ isset($assessmentDetails['building']) ? $assessmentDetails['fee_name'] : 'renewal' }} for correction.</p>
                @elseif ($payment->status === 'awaiting_payment' && $payment->renewal_correction_started_at)<p class="civic-fee-card__note">Treasury is reconciling this QR Ph request. Wait for confirmation before making any further payment.</p>
                @elseif ($payment->status === 'awaiting_payment')<p class="civic-fee-card__note">Awaiting payment. Do not pay more than once. If you already paid, check the status.</p>@if ($qr)<img alt="QR Ph payment instructions" src="data:image/png;base64,{{ $qr }}" style="width:240px;max-width:100%;margin:20px auto"><p>Expires: {{ $payment->qr_expires_at }} UTC</p>@else<p>These instructions have expired. Contact the issuing office before attempting another payment.</p>@endif<form method="POST" action="{{ route('business-permits.payment.check', $payment->id) }}">@csrf<button class="civic-button" type="submit">Check payment status →</button></form>
                @elseif ($payment->status === 'provider_confirmed')<p class="civic-fee-card__note">Payment confirmed by the provider. @if ($recordedReceipts->isNotEmpty())Treasury recorded {{ $recordedReceipts->pluck('receipt_number')->join(', ') }}.@elseif ($collection)Treasury collection has been recorded; official receipt details are pending.@else Treasury collection and official receipt are separate steps and are pending.@endif</p>
                @else<p class="civic-fee-card__note">Payment requires review. Do not pay again; contact the issuing office.</p>@endif
            </div>
        </div></div>
    </div>
    @if (($instantFulfilled ?? false) || ($receiptAvailable ?? false))
        <div class="container px-4 pb-8">
            @if ($instantFulfilled ?? false)<a class="underline" download href="{{ route('business-permits.document', $payment->application_id) }}">Download permit</a>@endif
            @if ($receiptAvailable ?? false)<a class="underline" href="{{ route('business-permits.receipt', $payment->application_id) }}">Download official receipt</a>@endif
        </div>
    @endif
</x-shop::layouts>
