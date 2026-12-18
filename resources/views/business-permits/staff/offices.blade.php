<x-admin::layouts>
    <x-slot:title>Office coordination</x-slot:title>
    <div class="permit-admin">
        @include('business-permits.admin-nav')

        <a href="{{ route('admin.business-permits.show', $application) }}">← Application #{{ $application }}</a>
        <h1 class="text-xl font-semibold">Office coordination</h1>
        @if(session('status')) <p role="status" class="permit-admin__notice permit-admin__notice--success">{{ session('status') }}</p> @endif
        @foreach($errors->all() as $error) <p role="alert" class="permit-admin__notice permit-admin__notice--error">{{ $error }}</p> @endforeach
        @if ($buildingTreasuryPayment)
            <p>Replacement checkout stays on hold while Treasury verifies the issued QR Ph.</p>
            @if (bouncer()->hasPermission('permit-treasury'))
                <a href="{{ route('admin.permit-treasury.show', $buildingTreasuryPayment) }}">Open Treasury reconciliation</a>
            @endif
        @endif
        @if ($correction)
            <p>Current charge classification: {{ $correction->corrected_name }} ({{ $correction->corrected_sku }}). {{ $correction->reason }}</p>
        @endif
        @if($canRoute && $action === 'route_offices')
            <form method="POST" class="flex flex-col gap-3">
                @csrf
                <input type="hidden" name="action" value="route">
                <label>Routing context <input name="context" required maxlength="255"></label>
                <p>Enter instructions for each office you want to assign.</p>
                @if (bouncer()->hasPermission('permit-maintenance'))
                    <a class="permit-admin__master" href="{{ route('admin.permit-maintenance.offices', ['municipality' => $municipality]) }}">Manage permit offices</a>
                @endif
                @foreach($offices as $office)
                    <label>{{ $office->name }} <input name="instructions[{{ $office->id }}]" maxlength="255"></label>
                @endforeach
                <button class="primary-button">Record routing</button>
            </form>
        @endif
        @forelse($work as $item)
            <section class="permit-admin__card permit-admin__stack">
                <h2 class="font-semibold">{{ $item->office_name }}</h2>
                <p>{{ $item->instructions }}</p>
                @if ($projectService && $item->may_act)
                    <ul>@foreach ($requiredBuildingDocuments as $kind => $label)
                        <li><a href="{{ route('admin.business-permits.building-document', [$application, $kind]) }}">{{ $label }} (PDF)</a></li>
                    @endforeach</ul>
                @endif
                @if ($projectService && $item->may_act && $buildingHistory->isNotEmpty())
                    <section aria-label="Document correction history">
                        <h3 class="font-semibold">Document correction history</h3>
                        <ul class="list-disc pl-5">
                            @foreach ($buildingHistory as $entry)
                                <li>
                                    {{ $projectService::DOCUMENTS[$entry->kind] }} · Requested by {{ $entry->requested_by_name }} · {{ $entry->requested_at }} UTC
                                    <p>{{ $entry->reason }}</p>
                                    <a href="{{ route('admin.business-permits.building-document', [$application, $entry->kind, 'version' => 'original']) }}">Original PDF</a>
                                    @if ($entry->resubmitted_at)
                                        <a href="{{ route('admin.business-permits.building-document', [$application, $entry->kind, 'version' => $entry->id]) }}">Replacement PDF</a>
                                        <span>Resubmitted {{ $entry->resubmitted_at }} UTC</span>
                                    @else
                                        <span>Awaiting applicant replacement</span>
                                    @endif
                                    @if ($entry->superseded_assessment_id)
                                        <a href="{{ route('admin.permit-assessments.show', $entry->superseded_assessment_id) }}">Superseded assessment #{{ $entry->superseded_assessment_id }}</a>
                                    @endif
                                    @if ($entry->reviewed_at)
                                        <p>{{ $entry->superseded_assessment_id ? 'Engineering re-review recorded' : 'Engineering replacement review recorded' }} · {{ $entry->review_reference }} · {{ $entry->reviewed_by_name ?? 'Staff #'.$entry->reviewed_by }} · {{ $entry->reviewed_at }} UTC</p>
                                    @endif
                                </li>
                            @endforeach
                        </ul>
                    </section>
                @endif
                @if($item->ordered_at)
                    <p>Office outcome: ₱{{ $item->amount }} · {{ $item->order_reference }}</p>
                @endif
                @if($item->certified_at)
                    <p>Certified · {{ $item->certification_note }}</p>
                @endif
                @php $canReviewDocuments = $action === 'collect_office_orders' && (! $item->ordered_at || $buildingRereview) && $item->may_act && ! $buildingPending; @endphp
                @if ($projectService && $item->may_act && ($canReviewDocuments || $canReturnApprovedProject))
                    <form method="POST" class="permit-admin__stack">
                        @csrf
                        <input type="hidden" name="action" value="{{ $canReturnApprovedProject ? 'correct-approved-document' : 'correct-document' }}">
                        <label>Document to replace
                            <select name="kind" required>
                                <option value="">Choose a document</option>
                                @foreach ($requiredBuildingDocuments as $kind => $label)
                                    <option value="{{ $kind }}">{{ $label }}</option>
                                @endforeach
                            </select>
                        </label>
                        <label>Reason for replacement <textarea name="reason" maxlength="2000" required></textarea></label>
                        <div><button type="submit" class="secondary-button">{{ $canReturnApprovedProject ? 'Return approved '.$projectService::NAME.' for document correction' : 'Request document replacement' }}</button></div>
                    </form>
                @endif
                @if ($canReviewDocuments)
                    @if ($correctionOptions && $item->assignment)
                        <form method="POST" class="permit-admin__disclosure permit-admin__stack">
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
                            @if (bouncer()->hasPermission('catalog.products'))
                                <a class="permit-admin__master" href="{{ route('admin.catalog.products.index') }}">View catalogue classifications</a>
                            @endif
                            <p class="permit-admin__muted">Options follow the rule revision pinned to this application.</p>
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
                        <button class="primary-button">{{ $buildingRereview ? 'Record Engineering re-review' : 'Record office outcome' }}</button>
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
                    <p class="permit-admin__pill">Routing: {{ match ($item->assignment->kind) {
                        'office' => 'Office inbox', 'officer' => 'Assigned officer', 'delegate' => 'Authorized delegate',
                        default => 'Waiting for an authorized assignment',
                    } }}</p>
                    @if ($canReassign && (($action === 'collect_office_orders' && (!$item->ordered_at || $buildingRereview)) || ($action === 'certify_office_work' && !$item->certified_at)))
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
                            <a class="permit-admin__master" href="{{ route('admin.permit-maintenance.assignments', ['municipality' => $municipality]) }}">Manage office memberships</a>
                            <label>Reason for reassignment <input name="reason" required maxlength="255"></label>
                            <button class="secondary-button">Reassign task</button>
                        </form>
                    @endif
                @endif
            </section>
        @empty
            <p class="permit-admin__card permit-admin__empty">No office assignments for your account on this application.</p>
        @endforelse
        @if ($history->isNotEmpty())
            <section class="permit-admin__card permit-admin__stack">
                <h2 class="font-semibold">Assignment history</h2>
                @foreach ($history as $event)
                    <p>{{ $event->created_at }} · {{ $event->actor_name ?? ($event->actor_id ? 'Staff #'.$event->actor_id : 'Municipal permit system') }} · {{ $event->kind }} {{ $event->assignee_name }} · {{ $event->reason }}</p>
                @endforeach
            </section>
        @endif
    </div>
</x-admin::layouts>
