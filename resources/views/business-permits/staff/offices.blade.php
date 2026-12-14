<x-admin::layouts>
    <x-slot:title>Office coordination</x-slot:title>
    <div class="flex flex-col gap-4 p-6">
        <a href="{{ route('admin.business-permits.show', $application) }}">← Application #{{ $application }}</a>
        <h1 class="text-xl font-semibold">Office coordination</h1>
        @if(session('status')) <p role="status">{{ session('status') }}</p> @endif
        @foreach($errors->all() as $error) <p role="alert">{{ $error }}</p> @endforeach
        @if ($correction)
            <p>Current charge classification: {{ $correction->corrected_name }} ({{ $correction->corrected_sku }}). {{ $correction->reason }}</p>
        @endif
        @if($canRoute && $action === 'route_offices')
            <form method="POST" class="flex flex-col gap-3">
                @csrf
                <input type="hidden" name="action" value="route">
                <label>Routing context <input name="context" required maxlength="255"></label>
                <p>Enter instructions for each office you want to assign.</p>
                @foreach($offices as $office)
                    <label>{{ $office->name }} <input name="instructions[{{ $office->id }}]" maxlength="255"></label>
                @endforeach
                <button class="primary-button">Record routing</button>
            </form>
        @endif
        @forelse($work as $item)
            <section class="rounded-lg border p-4">
                <h2 class="font-semibold">{{ $item->office_name }}</h2>
                <p>{{ $item->instructions }}</p>
                @if($item->ordered_at)
                    <p>Office outcome: ₱{{ $item->amount }} · {{ $item->order_reference }}</p>
                @endif
                @if($item->certified_at)
                    <p>Certified · {{ $item->certification_note }}</p>
                @endif
                @if($action === 'collect_office_orders' && !$item->ordered_at && $item->may_act)
                    @if ($correctionOptions && $item->assignment)
                        <form method="POST" class="mb-4 flex flex-col gap-3">
                            @csrf
                            <input type="hidden" name="action" value="correct-classification">
                            <input type="hidden" name="office" value="{{ $item->office_id }}">
                            <label>Corrected classification
                                <select name="sku" required>
                                    @foreach ($correctionOptions as $sku => $choice)
                                        <option value="{{ $sku }}">{{ $choice['classification_name'] }} ({{ $sku }})</option>
                                    @endforeach
                                </select>
                            </label>
                            <label>Reason for correction <input name="reason" required maxlength="255"></label>
                            <button class="secondary-button">Record classification correction</button>
                        </form>
                    @endif
                    <form method="POST" class="mt-3 flex flex-col gap-3">
                        @csrf
                        <input type="hidden" name="action" value="order">
                        <input type="hidden" name="office" value="{{ $item->office_id }}">
                        <label>Amount in pesos (0.00 for no charge) <input name="amount" required placeholder="0.00"></label>
                        <label>Order reference or no-charge reason <input name="reference" required maxlength="255"></label>
                        <button class="primary-button">Record office outcome</button>
                    </form>
                @elseif($action === 'certify_office_work' && !$item->certified_at && $item->may_act)
                    <form method="POST" class="mt-3 flex flex-col gap-3">
                        @csrf
                        <input type="hidden" name="action" value="certify">
                        <input type="hidden" name="office" value="{{ $item->office_id }}">
                        <label>Certification note <input name="note" required maxlength="255"></label>
                        <button class="primary-button">Certify office work</button>
                    </form>
                @endif
                @if ($item->assignment)
                    <p>Routing: {{ match ($item->assignment->kind) {
                        'office' => 'Office inbox', 'officer' => 'Assigned officer', 'delegate' => 'Authorized delegate',
                        default => 'Waiting for an authorized assignment',
                    } }}</p>
                    @if ($canReassign && (($action === 'collect_office_orders' && !$item->ordered_at) || ($action === 'certify_office_work' && !$item->certified_at)))
                        <form method="POST" class="mt-3 flex flex-col gap-3">
                            @csrf
                            <input type="hidden" name="action" value="reassign">
                            <input type="hidden" name="office" value="{{ $item->office_id }}">
                            <label>Assignee
                                <select name="assignee">
                                    <option value="">Apply office and delegation rules</option>
                                    @foreach ($item->eligible_staff as $id => $name)<option value="{{ $id }}">{{ $name }}</option>@endforeach
                                </select>
                            </label>
                            <label>Reason for reassignment <input name="reason" required maxlength="255"></label>
                            <button class="secondary-button">Reassign task</button>
                        </form>
                    @endif
                @endif
            </section>
        @empty
            <p>No office assignments for your account on this application.</p>
        @endforelse
        @if ($history->isNotEmpty())
            <section class="rounded border p-4">
                <h2 class="font-semibold">Assignment history</h2>
                @foreach ($history as $event)
                    <p>{{ $event->created_at }} · {{ $event->actor_name ?? ($event->actor_id ? 'Staff #'.$event->actor_id : 'Municipal permit system') }} · {{ $event->kind }} {{ $event->assignee_name }} · {{ $event->reason }}</p>
                @endforeach
            </section>
        @endif
    </div>
</x-admin::layouts>
