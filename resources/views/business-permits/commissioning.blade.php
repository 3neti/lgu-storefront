<x-admin::layouts>
    <x-slot:title>Permit Workflow</x-slot:title>

    <div class="permit-admin">
        @include('business-permits.admin-nav')
        <div class="permit-admin__heading">
            <div>
                <h1>Permit Workflow</h1>
                <p>Configure staffing, publish municipal rules, and check readiness for new permit applications.</p>
                <a class="permit-admin__master" href="{{ route('admin.permit-commissioning.guide') }}">Open commissioning guide</a>
            </div>
        </div>
        @if (session('status'))
            <p role="status" class="permit-admin__notice permit-admin__notice--success">{{ session('status') }}</p>
        @endif
        @if ($errors->any())
            <ul role="alert" class="permit-admin__notice permit-admin__notice--error">
                @foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach
            </ul>
        @endif

        <div class="permit-admin__layout">
            <div class="permit-admin__stack">
                <section class="permit-admin__card permit-admin__stack" aria-labelledby="pilot-activation">
                    <div class="permit-admin__card-head">
                        <h2 id="pilot-activation">Pilot activation</h2>
                        <span class="permit-admin__pill {{ $activePilot ? 'permit-admin__pill--success' : '' }}">{{ $activePilot ? 'Active' : 'Inactive' }}</span>
                    </div>
                    @if ($activePilot)
                        <p class="permit-admin__notice permit-admin__notice--success">Active rule revision #{{ $activePilot->revision_id }} · Activation #{{ $activePilot->id }} · {{ $activePilot->authority_reference }}</p>
                        <form method="POST" action="{{ route('admin.permit-commissioning.pilot.deactivate', $activePilot->id) }}">
                            @csrf
                            <button class="secondary-button">Deactivate pilot for new submissions</button>
                        </form>
                    @else
                        <p class="permit-admin__muted">Select a published rule revision and check readiness before opening checkout for new submissions.</p>
                    @endif
                    @if ($revisions->isEmpty())
                        <p>Publish a rule revision with the municipality’s approved fees and exceptions before checking pilot readiness.</p>
                        <a class="self-start text-blue-700 underline" href="{{ route('admin.permit-commissioning.rule-preview') }}#publish-rule-revision">Review rules for publication</a>
                    @else
                        <form method="GET" action="{{ route('admin.permit-commissioning.show') }}" class="permit-admin__stack">
                            <div class="permit-admin__fields">
                                <div>
                                    <label>Published rule revision
                                        <select name="pilot_revision" required>
                                            <option value="">Select a revision</option>
                                            @foreach ($revisions as $revision)
                                                <option value="{{ $revision->id }}" @selected($pilotRevision === (int) $revision->id)>#{{ $revision->id }} · {{ $revision->municipality_key }}</option>
                                            @endforeach
                                        </select>
                                    </label>
                                    <a class="permit-admin__master" href="{{ route('admin.permit-commissioning.rule-preview') }}#publish-rule-revision">Manage rule revisions</a>
                                </div>
                                <div>
                                    <label>Pilot office workflow
                                        <select name="pilot_definition">
                                            <option value="">No office workflow selected</option>
                                            @foreach ($definitions->where('workflow', 'office_permit') as $definition)
                                                <option value="{{ $definition->id }}" @selected($pilotDefinition === (int) $definition->id)>{{ $definition->municipality_key }} · v{{ $definition->version }} · #{{ $definition->id }}</option>
                                            @endforeach
                                        </select>
                                    </label>
                                    <a class="permit-admin__master" href="{{ route('admin.permit-commissioning.definitions.index') }}">Manage workflow definitions</a>
                                </div>
                            </div>
                            <div><button class="primary-button">Check pilot readiness</button></div>
                        </form>
                        @if ($pilotReview)
                            @if (! empty($pilotReview['results']))
                                <div class="permit-admin__table">
                                    <table>
                                        <thead><tr><th scope="col">Classification</th><th scope="col">Premises unchanged</th><th scope="col">Premises altered</th></tr></thead>
                                        <tbody>
                                            @foreach ($pilotReview['results'] as $sku => $answers)
                                                <tr>
                                                    <th scope="row">{{ $sku }}</th>
                                                    @foreach ($answers as $answer)
                                                        <td>
                                                            @if ($answer['tasks'])
                                                                {{ implode(', ', array_column($answer['tasks'], 'action')) }}
                                                            @elseif ($answer['total_minor'] !== null)
                                                                ₱{{ number_format($answer['total_minor'] / 100, 2) }}
                                                            @else
                                                                Review required
                                                            @endif
                                                        </td>
                                                    @endforeach
                                                </tr>
                                            @endforeach
                                        </tbody>
                                    </table>
                                </div>
                            @endif
                            @if ($pilotReview['errors'])
                                <div class="permit-admin__notice permit-admin__notice--warning" role="alert">
                                    <h3 class="font-semibold">Resolve these items before activation</h3>
                                    <ul class="list-disc pl-5">
                                        @foreach ($pilotReview['errors'] as $error)<li>{{ $error }}</li>@endforeach
                                    </ul>
                                </div>
                            @else
                                <form method="POST" action="{{ route('admin.permit-commissioning.pilot.activate') }}" class="permit-admin__stack">
                                    @csrf
                                    <p class="permit-admin__notice permit-admin__notice--success">Readiness checks passed. Review the scope above before activating.</p>
                                    <input type="hidden" name="pilot_revision" value="{{ $pilotRevision }}">
                                    <input type="hidden" name="pilot_definition" value="{{ $pilotDefinition }}">
                                    <label>Municipal sign-off reference <input name="pilot_authority" required maxlength="120"></label>
                                    <label class="permit-admin__check"><input name="pilot_confirmed" type="checkbox" value="1" required> Treasury and the permitting office approved activation, and the supervised payment and scheduler checks are complete.</label>
                                    <button class="primary-button self-start">Activate pilot</button>
                                </form>
                            @endif
                        @endif
                    @endif
                </section>

                @if ($draft)
                    <section id="review-workflow-settings" class="permit-admin__card permit-admin__stack">
                        <h2 class="font-semibold">Review draft</h2>
                        <p>Default: {{ $modes[$draft['default']['mode']] }} · Definition #{{ $draft['default']['definition_id'] }}</p>
                        <ul>
                            @foreach ($draft['overrides'] as $sku => $selection)
                                <li>{{ $sku }} · {{ $modes[$selection['mode']] }} · Definition #{{ $selection['definition_id'] }}</li>
                            @endforeach
                        </ul>
                        @include('business-permits.commissioning-selected-inputs')
                        @if ($readiness)
                            <p class="mt-3 font-medium">Resolve these items before publishing</p>
                            <ul class="list-disc pl-5">
                                @foreach ($readiness as $item)<li>{{ $item }}</li>@endforeach
                            </ul>
                        @elseif ((int) $row->reviewed_by === (int) auth()->guard('admin')->id())
                            <form class="mt-3" method="POST" action="{{ route('admin.permit-commissioning.publish') }}">
                                @csrf
                                <input type="hidden" name="review_token" value="{{ $row->review_token }}">
                                <button class="primary-button">Publish for new applications</button>
                            </form>
                        @else
                            <p>Review this configuration with your account before publishing.</p>
                        @endif
                    </section>
                @endif

                <form id="staffing-settings" class="permit-admin__card permit-admin__stack" method="POST" action="{{ route('admin.permit-commissioning.review') }}">
                    @csrf
                    <div>
                        <h2>Staffing settings</h2>
                        <p class="permit-admin__muted">Set the municipality default and add exceptions for individual classifications.</p>
                        <a class="permit-admin__master" href="{{ route('admin.permit-commissioning.definitions.index') }}">Manage published definitions</a>
                        @if (bouncer()->hasPermission('catalog.products'))
                            <a class="permit-admin__master" href="{{ route('admin.catalog.products.index') }}">Manage catalogue SKUs</a>
                        @endif
                    </div>
                    @php($editing = $draft ?? $published ?? ['default' => ['mode' => '', 'definition_id' => 0], 'overrides' => []])
                    @foreach (['default' => 'Municipality default'] + array_combine($skus, $skus) as $key => $label)
                        @if ($loop->index === 1)
                            <details class="permit-admin__disclosure" @if ($errors->has('overrides.*')) open @endif>
                                <summary>Per-SKU overrides ({{ count($editing['overrides']) }} configured)</summary>
                                <div class="permit-admin__stack">
                        @endif
                        @php($selection = $key === 'default' ? $editing['default'] : ($editing['overrides'][$key] ?? []))
                        @php($field = $key === 'default' ? 'default' : 'overrides['.$key.']')
                        <fieldset class="permit-admin__fields">
                            <legend class="mb-2 font-semibold">{{ $label }}</legend>
                            <label class="flex flex-col gap-1">Staffing mode
                                <select class="rounded border p-2 dark:bg-gray-900" name="{{ $field }}[mode]" @required($key === 'default')>
                                    <option value="">{{ $key === 'default' ? 'Choose a mode' : 'Use municipality default' }}</option>
                                    @foreach ($modes as $mode => $name)
                                        <option value="{{ $mode }}" @selected(($selection['mode'] ?? '') === $mode)>{{ $name }}</option>
                                    @endforeach
                                </select>
                            </label>
                            <label class="flex flex-col gap-1">Published definition
                                <select class="rounded border p-2 dark:bg-gray-900" name="{{ $field }}[definition_id]">
                                    <option value="">Select a definition</option>
                                    @foreach ($definitions as $definition)
                                        <option value="{{ $definition->id }}" @selected((int) ($selection['definition_id'] ?? 0) === (int) $definition->id)>{{ $definition->municipality_key }} · {{ $definition->workflow }} v{{ $definition->version }} (#{{ $definition->id }})</option>
                                    @endforeach
                                </select>
                            </label>
                        </fieldset>
                        @if ($loop->last && $key !== 'default')
                                </div>
                            </details>
                        @endif
                    @endforeach
                    <div><button class="primary-button">Review workflow settings</button></div>
                </form>
            </div>

            <aside class="permit-admin__stack" aria-label="Commissioning shortcuts">
                <section class="permit-admin__card permit-admin__stack">
                    <h2>Setup & maintenance</h2>
                    <div class="permit-admin__links">
                        <a href="{{ route('admin.permit-commissioning.definitions.index') }}">Workflow definitions <span aria-hidden="true">→</span></a>
                        <a href="{{ route('admin.permit-commissioning.templates.index') }}">Permit templates <span aria-hidden="true">→</span></a>
                        <a href="{{ route('admin.permit-classifications.index') }}">Lines of Business <span aria-hidden="true">→</span></a>
                        <a href="{{ route('admin.permit-commissioning.questions.show') }}">Application questions <span aria-hidden="true">→</span></a>
                        <a href="{{ route('admin.permit-commissioning.fees.edit') }}">Fee rules editor <span aria-hidden="true">→</span></a>
                        <a href="{{ route('admin.permit-commissioning.rule-preview') }}">Advanced rule entry <span aria-hidden="true">→</span></a>
                        @if (bouncer()->hasPermission('permit-maintenance'))
                            <a href="{{ route('admin.permit-maintenance.offices') }}">Offices and staff assignments <span aria-hidden="true">→</span></a>
                        @endif
                        @if (bouncer()->hasPermission('settings.roles.create'))
                            <a href="{{ route('admin.permit-starters.show') }}">Import starter offices and roles <span aria-hidden="true">→</span></a>
                        @endif
                    </div>
                </section>
                <section class="permit-admin__card permit-admin__stack">
                    <h2 class="font-semibold">Published staffing</h2>
                    @if ($published)
                        <p class="permit-admin__muted">Default: {{ $modes[$published['default']['mode']] }} · Definition #{{ $published['default']['definition_id'] }}</p>
                        <ul>
                            @foreach ($published['overrides'] as $sku => $selection)
                                <li>{{ $sku }} · {{ $modes[$selection['mode']] }} · Definition #{{ $selection['definition_id'] }}</li>
                            @endforeach
                        </ul>
                    @else
                        <p class="permit-admin__muted">No staffing settings have been published.</p>
                    @endif
                </section>

            </aside>
        </div>
    </div>
</x-admin::layouts>
