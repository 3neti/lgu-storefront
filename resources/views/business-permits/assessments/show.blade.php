<x-admin::layouts>
    <x-slot:title>Permit assessment</x-slot:title>
    <div class="permit-admin">
        @include('business-permits.admin-nav')
        <div><a class="permit-admin__back" href="{{ route('admin.permit-assessments.index') }}">← Assessment queue</a><h1 class="mt-3 permit-admin__title">{{ $record->business_name }}</h1><p class="mt-2 permit-admin__muted">{{ $correction->corrected_name ?? $record->fee_name }} · {{ match ($record->status) { 'draft' => 'Draft', 'submitted' => 'Submitted for verification', 'verified' => 'Verified · Awaiting approval', 'approved' => 'Approved assessment', 'superseded' => 'Superseded assessment', default => 'Unknown status' } }}</p></div>
        @if ($correction)
            <div class="permit-admin__card">
                <p><strong>Declared classification</strong> {{ $record->fee_name }}</p>
                <p><strong>Revised charge classification</strong> <span>{{ $correction->corrected_name }}</span> ({{ $correction->corrected_sku }})</p>
                <p><strong>Reason for correction</strong> {{ $correction->reason }}</p>
            </div>
        @endif
        @if (session('status'))<p role="status" class="permit-admin__notice permit-admin__notice--success">{{ session('status') }}</p>@endif
        @if ($measuredFees)
            <section class="permit-admin__card" aria-label="Signed pricing inputs">
                <h2>Signed pricing inputs</h2>
                <dl>
                    <dt>Employee count</dt><dd>{{ $measuredFees['inputs']['employee_count'] }}</dd>
                    <dt>Floor area</dt><dd>{{ $measuredFees['inputs']['floor_area_m2'] }} m²</dd>
                    <dt>Question revision</dt><dd>#{{ $measuredFees['question_revision_id'] }}</dd>
                </dl>
            </section>
        @endif
        @if ($errors->any())<div role="alert" class="permit-admin__notice permit-admin__notice--error">@foreach ($errors->all() as $error)<p>{{ $error }}</p>@endforeach</div>@endif
        <p class="rounded bg-amber-50 p-4 text-sm text-amber-900">{{ $record->status === 'approved' ? 'This assessment is approved. Payment, official receipt, and permit issuance remain separate steps.' : 'Manually entered charges must be verified against the applicable authority. This assessment is not approved, payable, or a permit.' }}</p>
        <section class="permit-admin__table"><h2 class="text-lg font-semibold">Assessment lines</h2><table class="mt-4 w-full text-left text-sm"><thead><tr class="border-b"><th class="p-2">Charge</th><th class="p-2">Source reference</th><th class="p-2">Amount</th><th class="p-2">Receipt group</th><th class="p-2">Status</th><th></th></tr></thead><tbody>@forelse ($lines as $line)<tr class="border-b"><td class="p-2">{{ $line->description }}</td><td class="p-2">{{ $line->source_reference }}</td><td class="p-2">₱{{ number_format($line->amount, 2, ".", "") }}</td><td class="p-2">
            @if ($record->status === 'draft' && ! $line->voided_at)
                <form method="POST" action="{{ route('admin.permit-assessments.lines.receipt-group', [$record->id, $line->id]) }}" class="flex items-center gap-2">
                    @csrf
                    <input class="w-32 rounded border p-1" name="receipt_group" value="{{ $line->receipt_group }}" maxlength="48" placeholder="general" pattern="[a-z][a-z0-9]*(?:-[a-z0-9]+)*" aria-label="Receipt group for {{ $line->description }}">
                    <button class="underline" type="submit">Save group</button>
                </form>
            @else
                {{ \App\Domain\BusinessPermits\ReceiptGroups::label($line->receipt_group ?? 'general') }}
            @endif
        </td><td class="p-2">{{ $line->voided_at ? 'Voided' : 'Active' }}</td><td class="p-2">@if ($record->status === 'draft' && ! $line->voided_at)<form method="POST" action="{{ route('admin.permit-assessments.lines.void', [$record->id, $line->id]) }}">@csrf<button class="text-red-700 underline" type="submit">Void line</button></form>@endif</td></tr>@empty<tr><td colspan="6" class="p-3 text-gray-500">No charges added yet.</td></tr>@endforelse</tbody></table><p class="mt-4 font-semibold">{{ $record->status === 'draft' ? 'Draft total' : 'Submitted total' }}: ₱{{ number_format($record->submitted_total ?? $total, 2, ".", "") }}</p></section>
        @if ($record->status === 'draft')<section class="permit-admin__card"><h2 class="text-lg font-semibold">Add a charge</h2><form class="mt-4 flex max-w-xl flex-col gap-3" method="POST" action="{{ route('admin.permit-assessments.lines.add', $record->id) }}">@csrf<label for="description">Description</label><input class="rounded border p-2" id="description" name="description" maxlength="255" value="{{ old('description') }}" required><label for="amount">Amount in pesos</label><input class="rounded border p-2" id="amount" name="amount" inputmode="decimal" value="{{ old('amount') }}" required><label for="source_reference">Legal or schedule reference</label><input class="rounded border p-2" id="source_reference" name="source_reference" maxlength="255" value="{{ old('source_reference') }}" required><button class="primary-button self-start" type="submit">Add charge</button></form><form class="mt-6" method="POST" action="{{ route('admin.permit-assessments.submit', $record->id) }}">@csrf<button class="secondary-button" type="submit">Submit and lock for verification</button></form></section>@endif
        @if ($record->status === 'submitted' && bouncer()->hasPermission('permit-assessments.verify'))<section class="permit-admin__card"><h2 class="text-lg font-semibold">Verify assessment</h2><p class="mt-2 text-sm text-gray-500">Confirm the charges and their legal references. The verifier must not have prepared or submitted this assessment.</p><form class="mt-4" method="POST" action="{{ route('admin.permit-assessments.verify', $record->id) }}">@csrf<button class="primary-button" type="submit">Verify snapshot</button></form></section>@endif
        @if ($record->status === 'verified' && bouncer()->hasPermission('permit-assessments.approve'))<section class="permit-admin__card"><h2 class="text-lg font-semibold">Approve assessment</h2><p class="mt-2 text-sm text-gray-500">The approver must be different from the preparer, submitter, and verifier. Approval applies only to this verified snapshot.</p><form class="mt-4" method="POST" action="{{ route('admin.permit-assessments.approve', $record->id) }}">@csrf<button class="primary-button" type="submit">Approve assessment</button></form></section>@endif
        @if ($renewal && $record->status === 'approved' && bouncer()->hasPermission('permit-assessments')
            && (! $payment || $payment->status === 'closed_unpaid' || ($payment->status === 'ready' && ! $payment->pay_code && ! $payment->attempt_reference)))
            <section class="permit-admin__card">
                <h2 class="text-lg font-semibold">Return signed renewal for correction</h2>
                <p>Returning the renewal cancels the unpaid checkout and asks the applicant to sign again.</p>
                <form method="POST" action="{{ route('admin.permit-assessments.renewal-correction', $record->id) }}" class="mt-3 flex flex-col gap-2">
                    @csrf
                    <label for="correction-reason">Reason for correction</label>
                    <textarea id="correction-reason" name="reason" class="rounded border p-2" maxlength="1000" required>{{ old('reason') }}</textarea>
                    <button type="submit" class="secondary-button self-start">Return renewal for correction</button>
                </form>
            </section>
        @endif
        @if ($renewal && $payment?->attempt_reference && in_array($payment->status, ['awaiting_payment', 'review_required'], true) && bouncer()->hasPermission('permit-treasury'))
            <section class="permit-admin__card">
                <h2 class="text-lg font-semibold">Reconcile an issued QR before correction</h2>
                <a href="{{ route('admin.permit-treasury.show', $payment->id) }}">Open Treasury reconciliation</a>
            </section>
        @endif
        @if ($renewal)
            <section class="permit-admin__card">
                <h2 class="text-lg font-semibold">Signed renewal evidence</h2>
                <p>Prior permit {{ $renewal['permit_number'] }} · Receipts year {{ $renewal['receipts_year'] }}</p>
                @if (isset($renewal['activities']))
                    @foreach ($renewal['activities'] as $sku => $label)
                        <p>{{ $label }} · Declared gross receipts ₱{{ number_format($renewal['activity_receipts_minor'][$sku] / 100, 2) }}</p>
                    @endforeach
                @else
                    <p>Declared gross receipts ₱{{ number_format($renewal['declared_receipts_minor'] / 100, 2) }}</p>
                @endif
                <p>{{ $renewalSimulation ? 'Simulated QR Ph is enabled for this assessment.' : 'Live renewal payment is unavailable.' }}</p>
            </section>
        @endif
        @if ((! $renewal || $renewalSimulation || $payment) && $record->status === 'approved' && bouncer()->hasPermission('permit-payments'))<section class="permit-admin__card"><h2 class="text-lg font-semibold">Payment request</h2>@if ($payment)<p class="mt-3 text-sm">{{ str_replace('_', ' ', ucfirst($payment->status)) }}</p>@if ($payment->provider_checked_at)<p class="mt-2 text-sm">Provider reported ₱{{ number_format($payment->provider_collected_minor / 100, 2) }} of ₱{{ number_format($payment->provider_target_minor / 100, 2) }} · Checked {{ $payment->provider_checked_at }} UTC</p>@endif @if ($payment->status === 'awaiting_payment')<form class="mt-4" method="POST" action="{{ route('admin.permit-payments.reconcile', $payment->id) }}">@csrf<button class="primary-button" type="submit">Check provider payment status</button></form>@elseif ($payment->status === 'review_required')<p class="mt-2 text-sm">Payment needs review. Do not ask the applicant to pay again.</p>@elseif ($payment->status === 'provider_confirmed')<p class="mt-2 text-sm">Provider confirmation is recorded. Treasury collection and official receipt remain separate.</p>@endif @else<p class="mt-2 text-sm text-gray-500">Prepare a payment request for the exact approved amount.</p><form class="mt-4" method="POST" action="{{ route('admin.permit-payments.prepare', $record->id) }}">@csrf<button class="primary-button" type="submit">Prepare payment request</button></form>@endif</section>@endif
        <section class="permit-admin__card"><h2 class="text-lg font-semibold">Activity history</h2><ol class="mt-4 space-y-2 text-sm">@foreach ($events as $event)<li>{{ str_replace('_', ' ', ucfirst($event->action)) }}@if ($event->line_id) · line #{{ $event->line_id }}@endif · {{ $event->actor_name }} · {{ $event->created_at }}</li>@endforeach</ol></section>
    </div>
</x-admin::layouts>
