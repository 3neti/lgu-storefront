<div class="permit-admin__stack">
    <div>
        <h3 class="font-semibold">Selected revisions and template</h3>
        <p class="permit-admin__muted">Each selection is managed on its own screen. Publishing staffing settings applies the workflow choices shown above.</p>
    </div>
    <dl class="permit-admin__stack">
        <div>
            <dt><a class="permit-admin__master" href="{{ route('admin.permit-commissioning.questions.show') }}">Application questions</a></dt>
            <dd>
                @if ($questionError)
                    {{ $questionError }}
                @elseif ($questionRevision)
                    <a class="underline" href="{{ route('admin.permit-commissioning.questions.review', $questionRevision->id) }}">Revision #{{ $questionRevision->id }}</a>
                    · {{ count($questionClassifications) }} classifications
                @else
                    No question revision selected.
                @endif
            </dd>
            @if ($questionClassifications)
                <dd>
                    <details class="permit-admin__disclosure">
                        <summary>Question coverage</summary>
                        <ul class="list-disc pl-5">
                            @foreach ($questionClassifications as $sku)<li>{{ $activeClassifications[$sku] ?? $sku }}</li>@endforeach
                        </ul>
                    </details>
                </dd>
            @endif
        </div>
        <div>
            <dt><a class="permit-admin__master" href="{{ route('admin.permit-commissioning.fees.edit') }}">Staff-reviewed fixed fees</a></dt>
            <dd>
                @if ($feeError)
                    {{ $feeError }}
                @elseif ($feeRevision)
                    Revision #{{ $feeRevision }} · {{ count($feeClassifications) }} classifications
                @else
                    No fixed-fee revision selected.
                @endif
            </dd>
            <dd class="permit-admin__muted">Applies to covered classifications on the staff-reviewed path.</dd>
            @if ($feeClassifications)
                <dd>
                    <details class="permit-admin__disclosure">
                        <summary>Fixed-fee coverage</summary>
                        <ul class="list-disc pl-5">
                            @foreach ($feeClassifications as $sku)<li>{{ $activeClassifications[$sku] ?? $sku }}</li>@endforeach
                        </ul>
                    </details>
                </dd>
            @endif
        </div>
        <div>
            <dt><a class="permit-admin__master" href="{{ route('admin.permit-commissioning.templates.index') }}">Staff-issued permit template</a></dt>
            <dd>{{ $permitTemplate ? $permitTemplate->name.' · Version #'.$permitTemplate->id : 'Built-in municipal layout' }}</dd>
            <dd class="permit-admin__muted">The system uses this selection at issuance.</dd>
        </div>
    </dl>
</div>
