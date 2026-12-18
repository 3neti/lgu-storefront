<x-admin::layouts>
    <x-slot:title>Permit treasury record</x-slot:title>
    @php
        $project = \App\Domain\BusinessPermits\BuildingPermits::forSku($record->fee_sku);
    @endphp
    <div class="permit-admin">
        @include('business-permits.admin-nav')

        <div><a class="permit-admin__back" href="{{ route('admin.permit-treasury.index') }}">← Permit treasury</a><h1 class="mt-3 permit-admin__title">{{ $record->business_name }}</h1><p class="mt-2 permit-admin__muted">{{ $record->fee_name }} · {{ $record->owner_name }}</p></div>
        @if (session('status'))<p role="status" class="permit-admin__notice permit-admin__notice--success">{{ session('status') }}</p>@endif
        @if ($errors->any())<div role="alert" class="permit-admin__notice permit-admin__notice--error">@foreach ($errors->all() as $error)<p>{{ $error }}</p>@endforeach</div>@endif
        @if ($record->status !== 'provider_confirmed')
            <section class="permit-admin__card">
                <h2 class="text-lg font-semibold">{{ $project ? 'Original '.$project::NAME.' QR Ph' : 'QR Ph payment' }}</h2>
                <p>Amount ₱{{ number_format($record->amount_minor / 100, 2) }} · {{ $record->attempt_reference }}</p>
                @if ($record->status === 'closed_unpaid')
                    @if ($project)
                        <p>The original request is final and unpaid. Engineering can return the {{ $project::NAME }} for correction before a replacement checkout is opened.</p>
                        @if (bouncer()->hasPermission('business-permits'))
                            <a href="{{ route('admin.business-permits.offices', $record->application_id) }}">Open Engineering review</a>
                        @endif
                    @else
                        <p>The original request is final and unpaid. Return the renewal from its assessment before opening a new checkout.</p>
                        <a href="{{ route('admin.permit-assessments.show', $record->assessment_id) }}">Open renewal assessment</a>
                    @endif
                @else
                    <p>Collection stays blocked until the provider confirms the exact approved amount.</p>
                    @if ($record->status === 'review_required' && bouncer()->hasPermission('permit-payments'))
                        <form method="POST" action="{{ route('admin.permit-payments.reconcile', $record->id) }}">
                            @csrf
                            <button class="primary-button" type="submit">Recheck provider evidence</button>
                        </form>
                    @endif
                    @if ($record->provider_checked_at)
                        <p>Last checked {{ $record->provider_checked_at }} UTC · Provider amount ₱{{ number_format($record->provider_collected_minor / 100, 2) }}</p>
                    @endif
                    @if (($project || $isRenewal) && app()->environment('local', 'testing') && ! app(\App\Domain\BusinessPermits\PilotActivation::class)->current())
                        <form method="POST" action="{{ ($project ? route('admin.permit-treasury.service.reconcile', [$record->id, $project::SLUG]) : route('admin.permit-treasury.renewal-payment.reconcile', $record->id)) }}">
                            @csrf
                            <button class="primary-button" type="submit">Reconcile original QR for correction</button>
                        </form>
                    @endif
                @endif
            </section>
        @else
        <section class="permit-admin__card"><h2 class="text-lg font-semibold">Provider-confirmed payment</h2><p class="mt-3">Amount: ₱{{ intdiv($record->amount_minor, 100) }}.{{ str_pad((string) ($record->amount_minor % 100), 2, '0', STR_PAD_LEFT) }}</p><p class="mt-2 text-sm">Reference: {{ $record->external_reference }}</p><p class="mt-2 text-sm">Provider confirmed: {{ $record->provider_confirmed_at }} UTC</p></section>
        @if ($missingInvoice ?? false)
            <section class="permit-admin__card">
                <h2 class="text-lg font-semibold">Paid invoice missing or invalid</h2>
                <p>Resolve the Bagisto invoice before recording collection.</p>
                @if (bouncer()->hasPermission('permit-payments'))
                    <form method="POST" action="{{ route('admin.permit-payments.reconcile', $record->id) }}">
                        @csrf
                        <button class="primary-button" type="submit">Recover Bagisto invoice</button>
                    </form>
                @endif
            </section>
        @endif
        <section class="permit-admin__card"><h2 class="text-lg font-semibold">Treasury collection</h2>
            @if ($collection)<p class="mt-3">Recorded by {{ $collection->recorded_by_name }} · {{ $collection->recorded_at }} UTC</p>
            @elseif (! $missingInvoice)<p class="mt-3 text-sm">Record the provider-confirmed amount in the treasury workflow.</p><form class="mt-4" method="POST" action="{{ route('admin.permit-treasury.collect', $record->id) }}">@csrf<button class="primary-button" type="submit">Record collection</button></form>@endif
        </section>
        <section class="permit-admin__card"><h2 class="text-lg font-semibold">Official receipt</h2>
            @if ($collection)
                <p class="mt-3 text-sm">Record the official receipt number issued through your municipality’s authorized process for each group.</p>
                @foreach ($allocations as $group => $minor)
                    @php($suffix = $group === 'general' ? '' : '-'.$group)
                    <div class="mt-4 border-t pt-3">
                        <h3 class="font-semibold">{{ \App\Domain\BusinessPermits\ReceiptGroups::label($group) }} · ₱{{ sprintf('%d.%02d', intdiv($minor, 100), $minor % 100) }}</h3>
                        @if ($entry = $receipts->get($group))
                            <p>Receipt {{ $entry->receipt_number }} · {{ $entry->receipt_date }}</p>
                            <p class="text-sm">Recorded by {{ $entry->recorded_by_name }} · {{ $entry->recorded_at }} UTC</p>
                        @else
                            <form class="mt-2 flex max-w-xl flex-col gap-2" method="POST" action="{{ route('admin.permit-treasury.receipt', $record->id) }}">
                                @csrf
                                <input type="hidden" name="receipt_group" value="{{ $group }}">
                                <label for="receipt_number{{ $suffix }}">Official receipt number</label>
                                <input class="rounded border p-2" id="receipt_number{{ $suffix }}" name="receipt_number" maxlength="100" value="{{ old('receipt_group') === $group ? old('receipt_number') : '' }}" required>
                                <label for="receipt_date{{ $suffix }}">Receipt date</label>
                                <input class="rounded border p-2" id="receipt_date{{ $suffix }}" name="receipt_date" type="date" value="{{ old('receipt_group') === $group ? old('receipt_date') : '' }}" required>
                                <button class="primary-button self-start" type="submit">Record receipt details</button>
                            </form>
                        @endif
                    </div>
                @endforeach
            @else<p class="mt-3 text-sm">Record the treasury collection first.</p>@endif
        </section>
        @if ($adjustment)
            @php($money = fn ($minor) => '₱'.number_format($minor / 100, 2))
            <section class="permit-admin__card">
                <h2 class="text-lg font-semibold">{{ $project ? $project::NAME.' Treasury correction' : 'Treasury renewal correction' }}</h2>
                <p role="status">{{ ($supplementalReceipt || $resolution) ? 'Reconciled. Permit release can proceed.' : 'Permit release is on hold.' }}</p>
                <dl class="mt-3">
                    <dt>Original amount</dt><dd>{{ $money($adjustment->original_minor) }}</dd>
                    <dt>Revised amount</dt><dd>{{ $money($adjustment->revised_minor) }}</dd>
                    <dt>{{ $adjustment->delta_minor > 0 ? 'Additional amount' : 'Overpayment for review' }}</dt>
                    <dd>{{ $money(abs($adjustment->delta_minor)) }}</dd>
                    @if ($project)
                        <dt>Authority reference</dt><dd>{{ json_decode($adjustment->evidence, true)['authority'] }}</dd>
                    @endif
                    <dt>Reason</dt><dd>{{ $adjustment->reason }}</dd>
                </dl>
                @if ($adjustment->status === 'treasury_review')
                    <p>Awaiting Treasury decision on the overpayment.</p>
                    @if ($canAdjust)
                        <form method="POST" action="{{ route('admin.permit-treasury.renewal-decrease.resolve', $record->id) }}" class="mt-3 flex max-w-xl flex-col gap-2">
                            @csrf
                            <label for="treasury-disposition">Treasury decision</label>
                            <select name="disposition" id="treasury-disposition" class="rounded border p-2" required>
                                <option value="">Choose a decision</option>
                                <option value="credit" @selected(old('disposition') === 'credit')>Record simulated credit</option>
                                <option value="refund" @selected(old('disposition') === 'refund')>Record simulated refund</option>
                            </select>
                            <label for="resolution-reference">Treasury decision reference</label>
                            <input name="reference" id="resolution-reference" class="rounded border p-2" value="{{ old('reference') }}" maxlength="100" required>
                            <label for="resolution-amount">Overpayment amount in pesos</label>
                            <input name="amount" id="resolution-amount" class="rounded border p-2" value="{{ old('amount', number_format(abs($adjustment->delta_minor) / 100, 2, '.', '')) }}" inputmode="decimal" required>
                            <label><input type="checkbox" name="confirmed" value="1" required> I confirm Treasury authorized this simulated decision.</label>
                            <button class="primary-button self-start" type="submit">Record Treasury decision</button>
                        </form>
                    @endif
                @elseif ($resolution)
                    <p>Simulated {{ $resolution->disposition }} {{ $money($resolution->amount_minor) }} · {{ $resolution->reference }}</p>
                    <p>Reconciled total {{ $money($adjustment->revised_minor) }}</p>
                @elseif ($adjustment->status === 'supplement_confirmed')
                    <p>Supplemental simulated payment confirmed. Supplemental receipting is pending.</p>
                    <form method="POST" action="{{ route('admin.permit-treasury.renewal-supplement.receipt', $record->id) }}" class="mt-3 flex max-w-xl flex-col gap-2">
                        @csrf
                        <label for="supplement-receipt-number">Supplemental official receipt number</label>
                        <input id="supplement-receipt-number" class="rounded border p-2" name="receipt_number" maxlength="100" required>
                        <label for="supplement-receipt-date">Supplemental receipt date</label>
                        <input id="supplement-receipt-date" class="rounded border p-2" name="receipt_date" type="date" required>
                        <button class="primary-button self-start" type="submit">Record supplemental receipt</button>
                    </form>
                @elseif ($supplementalReceipt)
                    <p>Supplemental receipt {{ $supplementalReceipt->receipt_number }} · {{ $supplementalReceipt->receipt_date }}</p>
                    <p>Reconciled total {{ $money($adjustment->revised_minor) }}</p>
                @elseif ($supplementalQr)
                    <p>Development simulation. No money will be collected.</p>
                    <img width="240" height="240" alt="Simulated supplemental QR Ph" src="data:image/png;base64,{{ $supplementalQr }}">
                    <form method="POST" action="{{ route('admin.permit-treasury.renewal-supplement.reconcile', $record->id) }}">
                        @csrf
                        <button class="primary-button" type="submit">Check supplemental payment</button>
                    </form>
                @elseif ($adjustment->status === 'supplement_due' && $canAdjust)
                    <form method="POST" action="{{ route('admin.permit-treasury.renewal-supplement.qr', $record->id) }}">
                        @csrf
                        <button class="primary-button" type="submit">Generate supplemental simulated QR Ph</button>
                    </form>
                @endif
            </section>
        @elseif ($project && $canAdjust)
            <section class="permit-admin__card">
                <h2 class="text-lg font-semibold">Correct a receipted {{ $project::NAME }}</h2>
                <p>The original assessment, invoice, and receipt stay in the record. Enter the corrected total before permit authorization.</p>
                <form method="POST" action="{{ route('admin.permit-treasury.service.correction', [$record->id, $project::SLUG]) }}" class="mt-3 flex max-w-xl flex-col gap-2">
                    @csrf
                    <label for="building-corrected-fee">Corrected permit fee in pesos</label>
                    <input id="building-corrected-fee" class="rounded border p-2" name="corrected_fee" inputmode="decimal" value="{{ old('corrected_fee') }}" required>
                    <label for="building-correction-authority">Treasury authority reference</label>
                    <input id="building-correction-authority" class="rounded border p-2" name="authority" maxlength="160" value="{{ old('authority') }}" required>
                    <label for="building-correction-reason">Reason for correction</label>
                    <textarea id="building-correction-reason" class="rounded border p-2" name="reason" maxlength="1000" required>{{ old('reason') }}</textarea>
                    <button class="primary-button self-start" type="submit">Record Treasury correction</button>
                </form>
            </section>
        @elseif ($activities)
            <section class="permit-admin__card">
                <h2 class="text-lg font-semibold">Correct a receipted renewal</h2>
                <p>Record a Treasury correction before permit authorization. The original assessment, invoice, and receipt stay intact.</p>
                <form class="mt-3 flex max-w-xl flex-col gap-2" method="POST" action="{{ route('admin.permit-treasury.renewal-correction', $record->id) }}">
                    @csrf
                    <label for="treasury-activity">Activity</label>
                    <select id="treasury-activity" class="rounded border p-2" name="activity">
                        @foreach ($activities as $sku => $label)
                            <option value="{{ $sku }}" @selected(old('activity') === $sku)>{{ $label }}</option>
                        @endforeach
                    </select>
                    <label for="treasury-gross">Corrected gross receipts in pesos</label>
                    <input id="treasury-gross" class="rounded border p-2" name="gross_receipts" inputmode="decimal" maxlength="13" value="{{ old('gross_receipts') }}" required>
                    <label for="treasury-reason">Reason for correction</label>
                    <textarea id="treasury-reason" class="rounded border p-2" name="reason" maxlength="1000" required>{{ old('reason') }}</textarea>
                    <button class="primary-button self-start" type="submit">Record Treasury correction</button>
                </form>
            </section>
        @endif
        @endif
        @if ($paymentHistory->isNotEmpty())
            <section class="permit-admin__card">
                <h2 class="text-lg font-semibold">Payment activity</h2>
                <ul class="mt-2 space-y-2">
                    @foreach ($paymentHistory as $event)
                        <li>{{ match ($event->action) {
                            'review_required' => 'Payment held for review',
                            'invoice_recovered' => 'Bagisto invoice recovered',
                            default => 'Provider payment confirmed',
                        } }} · {{ $event->name ?? ucfirst($event->actor_type).' #'.$event->actor_id }} · {{ $event->created_at }} UTC</li>
                    @endforeach
                </ul>
            </section>
        @endif
    </div>
</x-admin::layouts>
