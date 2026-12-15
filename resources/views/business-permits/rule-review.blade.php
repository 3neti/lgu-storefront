<x-admin::layouts>
    <x-slot:title>Review commissioning rules</x-slot:title>
    <div class="permit-admin">
        @include('business-permits.admin-nav')

        @if ($feeForm)
            <a class="permit-admin__back" href="{{ route('admin.permit-commissioning.fees.edit', ['resume' => 1]) }}">← Back to edit</a>
        @else
            <a class="permit-admin__back" href="{{ route('admin.permit-commissioning.rule-preview') }}">← Rule preview</a>
        @endif
        <h1 class="permit-admin__title">Review fees for {{ Str::headline($data['municipality']) }}</h1>
        <p>Publishing saves a revision for commissioning. Checkout continues using its current policy.</p>
        @php($firstResult = reset($results))
        <p><strong>Approved fee source</strong> · {{ $firstResult['unchanged']['authority'] }}</p>
        @foreach ($results as $sku => $scenarios)
            <section class="permit-admin__card">
                <h2 class="font-semibold">{{ $classificationNames[$sku] ?? $sku }}</h2>
                @foreach ($scenarios as $scenario => $result)
                    <h3 class="mt-2 font-medium">{{ ucfirst($scenario) }} premises</h3>
                    <p class="permit-admin__muted">{{ $result['tasks'] ? 'Office review before assessment' : 'No office task required' }}</p>
                    @if ($result['total_minor'] !== null)
                        <p>Configured fees: ₱{{ number_format($result['total_minor'] / 100, 2) }}</p>
                    @endif
                    @if ($result['authority'] !== $firstResult['unchanged']['authority'])
                        <p>Approved fee source · {{ $result['authority'] }}</p>
                    @endif
                    @foreach ($result['fees'] as $office => $fee)
                        <p>{{ Str::headline($office) }} · {{ $fee['outcome'] === 'no_charge' ? 'No charge' : Str::headline($fee['outcome']) }} @if($fee['outcome'] === 'fixed') · ₱{{ number_format($fee['minor'] / 100, 2) }} @endif · {{ match (true) { $fee['source'] === 'Municipality' => 'Municipality-wide fee', str_starts_with($fee['source'], 'Category: ') => 'Shared fee group', default => 'Custom fee' } }}</p>
                    @endforeach
                    @foreach ($result['tasks'] as $task)
                        <p>{{ Str::headline($task['office']) }} · {{ $task['action'] }}</p>
                    @endforeach
                @endforeach
            </section>
        @endforeach
        <form method="POST" action="{{ route('admin.permit-commissioning.rules.publish') }}">
            @csrf
            <input type="hidden" name="token" value="{{ $token }}">
            <button class="primary-button">Publish rule revision</button>
        </form>
    </div>
</x-admin::layouts>
