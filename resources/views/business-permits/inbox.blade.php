@push('styles')<link rel="stylesheet" href="{{ asset('themes/municipal-storefront.css') }}">@endpush
<x-shop::layouts :has-header="false" :has-feature="false" :has-footer="false">
    <x-slot:title>Permit inbox | Municipal services</x-slot:title>
    <main class="civic-site civic-detail">
        <div class="civic-container civic-application">
            <a class="civic-detail__back" href="{{ route('business-permits.index') }}">← My applications</a>
            <h1>Permit inbox</h1>
            <p class="civic-application__intro">{{ trans_choice(':count unread update|:count unread updates', $unread) }}</p>

            @forelse ($messages as $message)
                @php
                    [$title, $action] = match ($message->kind) {
                        'assessment' => ['Assessment ready', 'Open assessment'],
                        'receipt' => ['Official receipt available', 'Download official receipt'],
                        'permit' => ['Business permit released', 'Open business permit'],
                    };
                @endphp
                <article class="civic-application__form">
                    <h2>{{ $title }}</h2>
                    <p>{{ $message->business_name }} · {{ $message->read_at ? 'Read' : 'Unread' }}</p>
                    <form method="post" action="{{ route('business-permits.inbox.open', [$message->kind, $message->reference]) }}">
                        @csrf
                        <button class="civic-button" type="submit">{{ $action }}</button>
                    </form>
                </article>
            @empty
                <p>Your assessments, official receipts and released permits will appear here.</p>
            @endforelse

            {{ $messages->links() }}
        </div>
    </main>
</x-shop::layouts>
