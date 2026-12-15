@props(['result', 'classificationName' => null, 'businessNames' => []])

@php
    $money = static function (int $minor): string {
        $value = abs($minor);
        return ($minor < 0 ? '−' : '').'₱'.number_format(intdiv($value, 100)).'.'.str_pad((string) ($value % 100), 2, '0', STR_PAD_LEFT);
    };
    $charges = array_filter($result['lines'], fn ($line) => $line['outcome'] !== 'no_charge');
    $noCharge = array_filter($result['lines'], fn ($line) => $line['outcome'] === 'no_charge');
@endphp

<section class="permit-admin__stack" aria-label="Fee breakdown">
    <h3>Assessment estimate</h3>
    <p>{{ $classificationName ?? $result['sku'] }} · {{ ucfirst(str_replace('_', ' ', $result['status'])) }}</p>
    @foreach ($result['issues'] as $issue)
        <p>{{ $issue }}</p>
    @endforeach
    @if ($charges)
        <div class="overflow-x-auto">
            <table class="w-full text-start">
                <thead><tr><th scope="col" class="p-2 text-start">Component</th><th scope="col" class="p-2 text-start">Basis</th><th scope="col" class="p-2 text-start">Office</th><th scope="col" class="p-2 text-end">Amount</th></tr></thead>
                <tbody>
                    @foreach ($charges as $fee)
                        <tr>
                            <td class="p-2">
                                <details>
                                    <summary class="cursor-pointer">
                                        {{ $fee['label'] }}
                                        @isset($fee['business_sku']) · {{ $businessNames[$fee['business_sku']] ?? $fee['business_sku'] }} @endisset
                                        · {{ Str::headline($fee['charge_type']) }}
                                    </summary>
                                    <dl class="mt-2">
                                        <dt>Component ID</dt><dd>{{ $fee['id'] }}</dd>
                                        <dt>Rule source</dt><dd>{{ $fee['source'] }}</dd>
                                        @if ($fee['authority'] ?? $result['authority']) <dt>Authority</dt><dd>{{ $fee['authority'] ?? $result['authority'] }}</dd> @endif
                                        @isset($fee['revision']) <dt>Rule revision</dt><dd>{{ $fee['revision'] }}</dd> @endisset
                                        @isset($fee['input']) <dt>Sample facts</dt><dd>{{ $fee['input'] }}</dd> @endisset
                                        @isset($fee['decision']) <dt>Office decision</dt><dd>{{ $fee['decision'] }}</dd> @endisset
                                        <dt>Revenue account</dt><dd>{{ $fee['revenue_account'] ?? 'Unmapped' }}</dd>
                                        <dt>Receipt group</dt><dd>{{ $fee['receipt_group'] ?? 'Unmapped' }}</dd>
                                    </dl>
                                </details>
                            </td>
                            <td class="p-2">
                                @if (isset($fee['message']))
                                    {{ $fee['message'] }}
                                @elseif (isset($fee['unit_minor']))
                                    {{ $fee['input'] }} × {{ $money($fee['unit_minor']) }} per employee
                                @elseif (isset($fee['band']))
                                    {{ $fee['input'] }} · {{ $fee['band']['min'] }}{{ isset($fee['band']['max']) ? '–'.$fee['band']['max'] : ' and above' }} m²
                                @else
                                    Fixed amount
                                @endif
                            </td>
                            <td class="p-2">{{ Str::headline($fee['office']) }}</td>
                            <td class="p-2 text-end">{{ $fee['amount_minor'] === null ? 'Pending' : $money($fee['amount_minor']) }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif

    @if ($noCharge || $result['tasks'])
        <h4>Required evaluations and no-charge outcomes</h4>
        <ul>
            @foreach ($result['tasks'] as $task)
                <li>{{ Str::headline($task['office']) }} · {{ $task['action'] }} · {{ $task['source'] }}</li>
            @endforeach
            @foreach ($noCharge as $fee)
                <li>{{ Str::headline($fee['office']) }} · {{ $fee['label'] }} · No charge · {{ $fee['source'] }} @isset($fee['decision']) · {{ $fee['decision'] }} @endisset</li>
            @endforeach
        </ul>
    @endif

    @if ($result['receipt_groups'])
        <h4>Proposed receipt-group subtotals</h4>
        <dl>
            @foreach ($result['receipt_groups'] as $group => $minor)
                <dt>{{ $group }}</dt><dd>{{ $money($minor) }}</dd>
            @endforeach
        </dl>
    @endif
    @if ($result['unmapped_count'])
        <p>Known charges without a receipt group <strong>{{ $money($result['unmapped_subtotal_minor']) }}</strong></p>
    @endif

    @if ($result['total_minor'] !== null)
        <p>Estimated total <strong>{{ $money($result['total_minor']) }}</strong></p>
    @elseif ($result['lines'])
        <p>Known subtotal <strong>{{ $money($result['known_subtotal_minor']) }}</strong></p>
        <p>The estimate needs more information or review.</p>
    @endif
</section>
