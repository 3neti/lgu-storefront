<x-admin::layouts>
    <x-slot:title>{{ $exceptionsOnly ? 'Treasury exceptions' : 'Cross-service reconciliation' }}</x-slot:title>
    <div class="permit-admin">
        @include('business-permits.admin-nav')

        <div>
            <a class="permit-admin__back" href="{{ route('admin.permit-treasury.index') }}">← Permit treasury</a>
            <h1 class="mt-3 permit-admin__title">{{ $exceptionsOnly ? 'Treasury exceptions' : 'Cross-service reconciliation' }}</h1>
            <p class="mt-2 permit-admin__muted">{{ $exceptionsOnly ? 'Review payment evidence, recover missing invoices, and complete official receipt groups.' : 'Trace each submitted application from its pinned fee revision through payment, receipting, and permit release.' }}</p>
            <nav class="mt-3 flex gap-4" aria-label="Treasury reports">
                <a class="permit-admin__back" href="{{ route('admin.permit-treasury.reconciliation') }}" @if (! $exceptionsOnly) aria-current="page" @endif>Cross-service reconciliation</a>
                <a class="permit-admin__back" href="{{ route('admin.permit-treasury.exceptions') }}" @if ($exceptionsOnly) aria-current="page" @endif>Treasury exceptions</a>
            </nav>
        </div>

        <section class="permit-admin__table">
            <div class="overflow-x-auto">
                <table class="w-full text-left text-sm">
                    <thead>
                        <tr class="border-b">
                            <th scope="col" class="p-3">Application</th>
                            <th scope="col" class="p-3">Assessment</th>
                            <th scope="col" class="p-3">QR Ph</th>
                            <th scope="col" class="p-3">Bagisto invoice</th>
                            <th scope="col" class="p-3">Official receipts</th>
                            <th scope="col" class="p-3">Permit release</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($applications as $application)
                            @php
                                $money = fn ($minor) => '₱'.number_format($minor / 100, 2);
                                $qrStatus = match ($application->payment_status) {
                                    'provider_confirmed' => 'Payment confirmed',
                                    'awaiting_payment' => 'QR Ph awaiting payment',
                                    'review_required' => 'Payment requires review',
                                    'closed_unpaid' => 'QR Ph closed unpaid',
                                    'ready' => 'QR Ph ready to generate',
                                    null => 'Payment request pending',
                                    default => str($application->payment_status)->replace('_', ' ')->ucfirst(),
                                };
                                $releaseStatus = match (true) {
                                    $application->released_at !== null => 'Permit released',
                                    $application->adjustment_status !== null && $application->adjustment_status !== 'reconciled' => 'Treasury correction hold',
                                    $application->issuance_id !== null => 'Issued · Awaiting release',
                                    $application->authorization_id !== null => 'Authorized · Awaiting issuance',
                                    $application->receipt_completed_at !== null => 'Awaiting authorization',
                                    $application->provider_confirmed_at !== null => 'Release pending receipt',
                                    $application->approved_hash === null => 'Release pending assessment approval',
                                    default => 'Release pending payment',
                                };
                                $treasuryDetail = in_array($application->payment_status, ['provider_confirmed', 'review_required'], true)
                                    || ($application->attempt_reference && in_array($application->payment_status, ['awaiting_payment', 'review_required', 'closed_unpaid'], true)
                                        && $application->service !== 'New Business Permit');
                            @endphp
                            <tr class="border-b align-top">
                                <th scope="row" class="p-3 font-medium">
                                    @foreach ($application->exceptions as $exception)
                                        <div class="mb-1"><span class="permit-admin__pill permit-admin__pill--warning">{{ $exception }}</span></div>
                                    @endforeach
                                    <div>{{ $application->business_name ?: 'Application #'.$application->id }}</div>
                                    <div class="permit-admin__muted">{{ $application->service }} · Application #{{ $application->id }}</div>
                                </th>
                                <td class="p-3">
                                    @if ($application->assessment_id && bouncer()->hasPermission('permit-assessments'))
                                        <a class="permit-admin__back" href="{{ route('admin.permit-assessments.show', $application->assessment_id) }}">Assessment #{{ $application->assessment_id }}</a>
                                    @elseif ($application->assessment_id)
                                        Assessment #{{ $application->assessment_id }}
                                    @else
                                        Assessment pending
                                    @endif
                                    @if ($application->submitted_total !== null)
                                        <div>₱{{ number_format($application->submitted_total, 2) }} · {{ str($application->assessment_status)->replace('_', ' ')->ucfirst() }}</div>
                                    @endif
                                    @if ($application->fee_revision)
                                        <div title="{{ $application->pin_hash }}">Fee revision #{{ $application->fee_revision }}</div>
                                    @else
                                        <div class="permit-admin__muted">No fee revision pinned</div>
                                    @endif
                                    @if ($application->approved_hash)
                                        <div class="permit-admin__muted" title="{{ $application->approved_hash }}">Snapshot {{ substr($application->approved_hash, 0, 12) }}</div>
                                    @endif
                                </td>
                                <td class="p-3">
                                    <div>{{ $qrStatus }}</div>
                                    @if ($application->amount_minor !== null)
                                        <div>{{ $money($application->amount_minor) }} requested</div>
                                    @endif
                                    @if ($application->provider_confirmed_at && $application->provider_collected_minor !== null)
                                        <div>{{ $money($application->provider_collected_minor) }} confirmed</div>
                                    @endif
                                    @if ($application->payment_status === 'review_required' && $application->provider_collected_minor !== null)
                                        <div>{{ $money($application->provider_collected_minor) }} reported by provider</div>
                                    @endif
                                    @if ($treasuryDetail)
                                        <a class="permit-admin__back" href="{{ route('admin.permit-treasury.show', $application->payment_id) }}">Treasury record</a>
                                    @endif
                                </td>
                                <td class="p-3">
                                    @forelse ($application->orders->flatMap(fn ($order) => $order->invoices) as $invoice)
                                        <div>
                                            @if (bouncer()->hasPermission('sales.invoices.view'))
                                                <a class="permit-admin__back" href="{{ route('admin.sales.invoices.view', $invoice->id) }}">Invoice #{{ $invoice->id }}</a>
                                            @else
                                                Invoice #{{ $invoice->id }}
                                            @endif
                                            <div>₱{{ number_format($invoice->grand_total, 2) }} · {{ ucfirst($invoice->state) }}</div>
                                        </div>
                                    @empty
                                        <div>{{ $application->payment_status === 'provider_confirmed' ? 'No linked invoice' : 'Invoice pending' }}</div>
                                    @endforelse
                                    @if (bouncer()->hasPermission('sales.orders.view'))
                                        @foreach ($application->orders as $order)
                                            <div><a class="permit-admin__back" href="{{ route('admin.sales.orders.view', $order->id) }}">Order #{{ $order->id }}</a></div>
                                        @endforeach
                                    @endif
                                </td>
                                <td class="p-3">
                                    @foreach ($application->receipts as $receipt)
                                        <div>{{ $receipt->receipt_number }} · {{ $money($receipt->amount_minor) }}</div>
                                    @endforeach
                                    @if (! $application->receipt_completed_at)
                                        <div>{{ $application->receipts->isEmpty() ? 'Official receipt pending' : 'Receipt coverage incomplete' }}</div>
                                    @endif
                                    @if ($application->adjustment_status)
                                        <div>Corrected total {{ $money($application->revised_minor) }} · {{ $application->adjustment_status === 'reconciled' ? 'Reconciled' : 'Treasury action pending' }}</div>
                                    @endif
                                </td>
                                <td class="p-3">
                                    <span class="permit-admin__pill {{ $application->released_at ? 'permit-admin__pill--success' : 'permit-admin__pill--warning' }}">{{ $releaseStatus }}</span>
                                    @if ($application->permit_number)
                                        <div>{{ $application->permit_number }}</div>
                                    @endif
                                    @if ($application->receipt_completed_at && bouncer()->hasPermission('permit-release'))
                                        <a class="permit-admin__back" href="{{ route('admin.permit-release.show', $application->id) }}">Release record</a>
                                    @endif
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="6" class="p-3 permit-admin__muted">{{ $exceptionsOnly ? 'No open Treasury exceptions.' : 'No submitted permit applications.' }}</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            <div class="mt-4">{{ $applications->links() }}</div>
        </section>
    </div>
</x-admin::layouts>
