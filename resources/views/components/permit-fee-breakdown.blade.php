@props(['result', 'classificationName' => null])

@php($money = fn (int $minor) => '₱'.number_format(intdiv($minor, 100)).'.'.str_pad((string) ($minor % 100), 2, '0', STR_PAD_LEFT))

<section class="permit-admin__stack" aria-label="Fee breakdown">
    <h3>{{ $classificationName ?? $result['sku'] }} · {{ ucfirst(str_replace('_', ' ', $result['status'])) }}</h3>
    @foreach ($result['issues'] as $issue)
        <p>{{ $issue }}</p>
    @endforeach
    @if ($result['lines'])
        <div class="overflow-x-auto">
            <table class="w-full text-start">
                <thead><tr><th class="p-2 text-start">Fee</th><th class="p-2 text-start">Rule and basis</th><th class="p-2 text-end">Amount</th></tr></thead>
                <tbody>
                    @foreach ($result['lines'] as $fee)
                        <tr>
                            <td class="p-2">{{ $fee['label'] }}@if (strcasecmp($fee['label'], $fee['office']) !== 0) · {{ ucfirst($fee['office']) }}@endif</td>
                            <td class="p-2">
                                {{ $fee['source'] }}
                                @isset($fee['input']) · {{ $fee['input'] }} @endisset
                                @isset($fee['unit_minor']) · {{ $money($fee['unit_minor']) }} per employee @endisset
                                @isset($fee['band'])
                                    · {{ $fee['band']['min'] }}{{ isset($fee['band']['max']) ? '–'.$fee['band']['max'] : ' and above' }} m²
                                @endisset
                                @isset($fee['message']) <p>{{ $fee['message'] }}</p> @endisset
                            </td>
                            <td class="p-2 text-end">{{ $fee['amount_minor'] === null ? 'Pending' : ($fee['outcome'] === 'no_charge' ? 'No charge' : $money($fee['amount_minor'])) }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
    @if ($result['tasks'])
        <h4>Required evaluations</h4>
        <ul>
            @foreach ($result['tasks'] as $task)
                <li>{{ $task['office'] }} · {{ $task['action'] }} · {{ $task['source'] }}</li>
            @endforeach
        </ul>
    @endif
    @if ($result['total_minor'] !== null)
        <p>Estimated total <strong>{{ $money($result['total_minor']) }}</strong></p>
    @elseif ($result['lines'])
        <p>Known subtotal <strong>{{ $money($result['known_subtotal_minor']) }}</strong></p>
        <p>The estimate needs more information or review.</p>
    @endif
</section>
