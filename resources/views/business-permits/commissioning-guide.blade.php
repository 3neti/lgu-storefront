<x-admin::layouts>
    <x-slot:title>Commissioning guide</x-slot:title>

    <div class="permit-admin">
        @include('business-permits.admin-nav')

        <div class="permit-admin__heading">
            <div>
                <h1 data-permit-tour-target="commissioning">Commissioning guide</h1>
                <p>Set up the New Business Permit service and review what applicants will use for new permits and renewals.</p>
            </div>
            <span class="permit-admin__pill {{ $activePilot ? 'permit-admin__pill--warning' : '' }}">Live pilot {{ $activePilot ? 'active' : 'inactive' }}</span>
        </div>

        @php
            $walkthroughActions = config('permit-walkthrough.actions');
            $showAction = fn (string $key) => $walkthroughActions[$key] ?? true;
        @endphp
        @if (is_array($walkthroughActions))
            @include('business-permits.commissioning-walkthrough')
        @endif

        @php
            $stepActions = ['catalogue', 'classifications', 'offices', 'questions', 'fees', 'template', 'definitions'];
            $steps = [
                ['Service catalogue', $productCount > 0, $productCount." products in Bagisto. Check the New Business Permit entry after import.", 'Import the service catalogue into Bagisto.', 'Catalogue imports', 'admin.settings.data_transfer.imports.index', 'settings.data_transfer.imports'],
                ['Lines of business', count($activeClassifications) > 0, count($activeClassifications)." active classifications.", 'Preview and apply a classification workbook.', 'Lines of Business', 'admin.permit-classifications.index', null],
                ['Offices and roles', $officeCount > 0 && $roleCount > 0, "{$officeCount} active offices and {$roleCount} imported role templates. Assign staff for any reviewed workflow.", "{$officeCount} active offices and {$roleCount} imported role templates. Preview the starter import or review your existing setup.", 'Starter offices and roles', 'admin.permit-starters.show', 'settings.roles.create'],
                ['Application questions', $questionRevision && ! $questionError, 'Question revision #'.($questionRevision->id ?? '').' is selected.', $questionError ?? 'Import the workbook, review and publish it, then select the revision.', 'Application questions', 'admin.permit-commissioning.questions.show', null],
                ['Fee rules', $feeRevision && ! $feeError, "Fixed-fee revision #{$feeRevision} is selected. Review coverage for the classifications you plan to offer.", $feeError ?? 'Preview and select a fixed-fee revision where you want staff-reviewed applications to use configured prices.', 'Fee rules editor', 'admin.permit-commissioning.fees.edit', null],
                ['Permit template', $permitTemplate !== null, 'Version #'.($permitTemplate->id ?? '').' is selected for staff issuance.', 'The built-in layout is available. Preview, publish and select a template to use municipal artwork.', 'Permit templates', 'admin.permit-commissioning.templates.index', null],
                ['Workflow settings', $published && ! $draft && ! $readiness, 'Staffing settings are published.', $draft ? 'A draft is ready to inspect below.' : ($published ? 'Review the staffing readiness issues below.' : 'Publish a workflow definition, then save your staffing choices for review.'), 'Workflow definitions', 'admin.permit-commissioning.definitions.index', null],
            ];
        @endphp

        <div class="permit-admin__layout permit-admin__commissioning-layout">
            <section class="permit-admin__card permit-admin__stack" aria-labelledby="setup-steps">
                <h2 id="setup-steps">Setup order</h2>
                <ol class="permit-admin__commissioning-steps">
                    @foreach ($steps as [$title, $configured, $done, $missing, $label, $route, $permission])
                        <li class="permit-admin__stack">
                            <div class="permit-admin__card-head">
                                <h3 class="font-semibold">{{ $loop->iteration }}. {{ $title }}</h3>
                                <span class="permit-admin__pill {{ $configured ? 'permit-admin__pill--success' : 'permit-admin__pill--warning' }}">{{ $configured ? 'Configured' : 'Review needed' }}</span>
                            </div>
                            <p>{{ $configured ? $done : $missing }}</p>
                            @if ($showAction($stepActions[$loop->index]) && (! $permission || bouncer()->hasPermission($permission)))
                                <a class="permit-admin__master" href="{{ route($route) }}">{{ $label }}</a>
                            @endif
                            @if ($route === 'admin.permit-starters.show' && $showAction('staff') && bouncer()->hasPermission('permit-maintenance'))
                                <a class="permit-admin__master" href="{{ route('admin.permit-maintenance.assignments') }}">Staff assignments</a>
                                <p class="permit-admin__muted">{{ $staffReady ? 'Three active accounts can cover independent assessment.' : 'Independent assessment staff are missing for the staff-reviewed path.' }}</p>
                            @endif
                        </li>
                    @endforeach
                </ol>
            </section>

            <section class="permit-admin__card permit-admin__stack" aria-labelledby="commissioning-preview">
                <h2 id="commissioning-preview">Preview before publishing workflow settings</h2>
                @if ($draft || $published)
                    <p>{{ $draft ? 'The After publishing column shows the saved staffing draft.' : 'Showing the published staffing settings.' }}</p>
                    @php
                        $overrides = array_keys(($draft['overrides'] ?? []) + ($published['overrides'] ?? []));
                        $describe = function (?array $selection) use ($definitions) {
                            if (! $selection) {
                                return 'No selection';
                            }
                            $definition = $definitions->get($selection['definition_id']);
                            $mode = \App\Domain\BusinessPermits\PermitCommissioning::MODES[$selection['mode']] ?? $selection['mode'];

                            return $definition
                                ? "{$mode} · {$definition->workflow} v{$definition->version} (#{$definition->id})"
                                : "{$mode} · Select a published definition";
                        };
                    @endphp
                    <div class="permit-admin__table">
                        <table>
                            <thead><tr><th scope="col">Classification</th><th scope="col">Published</th>@if ($draft)<th scope="col">After publishing</th>@endif</tr></thead>
                            <tbody>
                                <tr><th scope="row">Default</th><td>{{ $describe($published['default'] ?? null) }}</td>@if ($draft)<td>{{ $describe($draft['default']) }}</td>@endif</tr>
                                @foreach ($overrides as $sku)
                                    <tr>
                                        <th scope="row">{{ $activeClassifications[$sku] ?? $sku }}</th>
                                        <td>{{ $describe($published['overrides'][$sku] ?? $published['default'] ?? null) }}</td>
                                        @if ($draft)<td>{{ $describe($draft['overrides'][$sku] ?? $draft['default']) }}</td>@endif
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @else
                    <p>Save staffing settings for review to preview the default workflow and classification overrides here.</p>
                @endif

                @include('business-permits.commissioning-selected-inputs')

                @if ($readiness)
                    <details class="permit-admin__disclosure" open>
                        <summary>Workflow readiness issues ({{ count($readiness) }})</summary>
                        <ul class="list-disc pl-5">
                            @foreach ($readiness as $item)<li>{{ $item }}</li>@endforeach
                        </ul>
                    </details>
                @endif
                <div>
                    @if ($showAction('staffing'))
                        <a class="secondary-button" href="{{ route('admin.permit-commissioning.show') }}#{{ $draft ? 'review-workflow-settings' : 'staffing-settings' }}">{{ $draft ? 'Open workflow review' : 'Edit staffing settings' }}</a>
                    @endif
                </div>
            </section>
        </div>
        @if ($renewal)
            @include('business-permits.commissioning-renewal-readiness')
        @endif
        @foreach ($projectServices as $service)
            @php
                $serviceKey = $service::SLUG;
                $serviceRevision = $service->selected();
                $previousInput = old('commissioning_service') === $serviceKey;
            @endphp
            <section id="{{ $serviceKey }}" class="permit-admin__card permit-admin__stack" aria-labelledby="{{ $serviceKey }}-title">
                <h2 id="{{ $serviceKey }}-title">{{ $service::NAME }} commissioning</h2>
                <p>Publish the standard office workflow, assign Engineering staff, and create the virtual product <code>{{ $service::SKU }}</code>. Choose the required PDFs and the template for new applications.</p>
                @php $buildingRules = $serviceRevision ? json_decode($serviceRevision->rules, true) : []; @endphp
                @if ($serviceRevision)
                    <p>Selected revision #{{ $serviceRevision->id }} · Workflow #{{ $buildingRules['definition_id'] }} · ₱{{ number_format($buildingRules['fee_minor'] / 100, 2) }}</p>
                @endif
                @if (session('status'))<p role="status">{{ session('status') }}</p>@endif
                @if ($errors->any())<ul role="alert">@foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul>@endif
                <form action="{{ route('admin.permit-commissioning.service.publish', $serviceKey) }}" method="POST" class="permit-admin__stack">
                    @csrf
                    <input type="hidden" name="commissioning_service" value="{{ $serviceKey }}">
                    @if ($service::hasServiceSettings())
                        <label for="{{ $serviceKey }}-label">Storefront service label</label>
                        <input id="{{ $serviceKey }}-label" name="storefront_label" maxlength="80" required value="{{ $previousInput ? old('storefront_label', $service->storefrontLabel()) : $service->storefrontLabel() }}">
                        <input type="hidden" name="visible" value="0">
                        <label><input name="visible" value="1" type="checkbox" @checked($previousInput ? old('visible', $service->storefrontVisible()) : $service->storefrontVisible())> Accept new applications on the storefront</label>
                    @endif
                    <label for="{{ $serviceKey }}-workflow">Published office workflow</label>
                    <select name="definition" id="{{ $serviceKey }}-workflow" required>
                        <option value="">Choose an office workflow</option>
                        @foreach ($projectSettings['workflows'] as $workflow)
                            <option value="{{ $workflow->id }}" @selected((int) ($previousInput ? old('definition') : ($buildingRules['definition_id'] ?? 0)) === (int) $workflow->id)>{{ $workflow->municipality_key }} · v{{ $workflow->version }} (#{{ $workflow->id }})</option>
                        @endforeach
                    </select>
                    <label for="{{ $serviceKey }}-fee">Fixed development fee (centavos)</label>
                    <input id="{{ $serviceKey }}-fee" name="fee_minor" type="number" min="1" required value="{{ $previousInput ? old('fee_minor') : ($buildingRules['fee_minor'] ?? '') }}">
                    <fieldset class="permit-admin__stack">
                        <legend>Required PDFs</legend>
                        @foreach ($service::DOCUMENTS as $kind => $label)
                            <label><input name="documents[]" value="{{ $kind }}" type="checkbox" @checked(in_array($kind, ($previousInput ? old('documents', []) : ($buildingRules['documents'] ?? $service::DEFAULT_DOCUMENTS)), true))> {{ $label }}</label>
                        @endforeach
                    </fieldset>
                    <label for="{{ $serviceKey }}-template">Published {{ $service::NAME }} template</label>
                    @foreach ($projectSettings['templates']->whereNull('published_at') as $draftTemplate)
                        <p>{{ $draftTemplate->name }} · Draft, awaiting review and publication</p>
                    @endforeach
                    <p>To use a draft template, <a href="{{ route('admin.permit-commissioning.templates.index') }}">open Permit PDF templates</a>, review its merged specimen, and publish it. Then return here to select it.</p>
                    <select name="template" id="{{ $serviceKey }}-template">
                        <option value="">Built-in {{ $service::NAME }} layout</option>
                        @foreach ($projectSettings['templates'] as $template)
                            <option value="{{ $template->id }}" @disabled(! $template->published_at) @selected($template->published_at && (int) ($previousInput ? old('template') : ($buildingRules['template']['id'] ?? 0)) === (int) $template->id)>{{ $template->name }} · #{{ $template->id }}{{ $template->published_at ? '' : ' (draft)' }}</option>
                        @endforeach
                    </select>
                    <label><input name="confirmed" value="1" type="checkbox" required> Publish this configuration for new development applications.</label>
                    <div><button type="submit" class="secondary-button">Publish {{ $service::NAME }} configuration</button></div>
                </form>
            </section>
        @endforeach
    </div>
</x-admin::layouts>
