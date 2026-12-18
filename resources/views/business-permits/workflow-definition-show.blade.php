<x-admin::layouts>
    <x-slot:title>Review workflow definition</x-slot:title>

    <div class="permit-admin">
        @include('business-permits.admin-nav')
        <div class="permit-admin__heading">
            <div>
                <a class="permit-admin__back" href="{{ route('admin.permit-commissioning.definitions.index') }}">← Workflow definitions</a>
                <h1>{{ Str::headline($record->workflow) }} v{{ $record->version }}</h1>
                <p>{{ Str::headline($record->municipality_key) }} · Definition #{{ $record->id }}</p>
            </div>
            <div class="flex flex-wrap items-center gap-3">
                <span class="permit-admin__pill {{ $record->published_at ? 'permit-admin__pill--success' : 'permit-admin__pill--warning' }}">{{ $record->published_at ? 'Published' : 'Draft' }}</span>
                <a class="secondary-button" href="{{ route('admin.permit-commissioning.definitions.create', ['from' => $record->id]) }}">Create new version</a>
            </div>
        </div>
        @if (session('status'))
            <p class="permit-admin__notice permit-admin__notice--success" role="status">{{ session('status') }}</p>
        @endif
        @if ($validationError || $errors->any())
            <div class="permit-admin__notice permit-admin__notice--error" role="alert">
                @if ($validationError)<p>{{ $validationError }}</p>@endif
                @foreach ($errors->all() as $error)<p>{{ $error }}</p>@endforeach
            </div>
        @endif

        @if ($workflow)
            <div class="permit-workflow-studio">
                <section class="permit-admin__card permit-admin__stack">
                    <h2>Source YAML</h2>
                    <pre class="permit-admin__yaml permit-workflow-canvas" dir="ltr">{{ $record->definition }}</pre>
                </section>
                @include('business-permits.workflow-diagram')
            </div>
        @endif

        <div class="permit-admin__layout">
            <div class="permit-admin__stack">
                @if ($workflow)
                    <div class="permit-admin__card permit-admin__stack">
                        <h2>Steps and transitions</h2>
                        <div class="permit-admin__table">
                            <table>
                                <thead><tr><th scope="col">Step</th><th scope="col">Action</th><th scope="col">Assigned to</th><th scope="col">Outcome → Next step</th></tr></thead>
                                <tbody>
                                    @foreach ($workflow['steps'] as $step => $details)
                                        <tr>
                                            <th scope="row">{{ Str::headline($step) }}
                                                @if ($step === $workflow['start']) <span class="permit-admin__pill">Start</span>@endif
                                            </th>
                                            <td>{{ Str::headline($details['action']) }}</td>
                                            <td>{{ Str::headline($details['assigned_to']) }}</td>
                                            <td>
                                                @forelse ($details['transitions'] as $outcome => $target)
                                                    <div>{{ Str::headline($outcome) }} → {{ Str::headline($target) }}</div>
                                                @empty
                                                    <span class="permit-admin__muted">End of workflow</span>
                                                @endforelse
                                                @foreach ($details['guarded_transitions'] ?? [] as $outcome => $transition)
                                                    <div>{{ Str::headline($outcome) }} → {{ Str::headline($transition['target']) }}</div>
                                                    <small>Requires {{ Str::lower(Str::headline($transition['guard'])) }}</small>
                                                @endforeach
                                            </td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    </div>
                @endif
                @unless ($workflow)
                <details class="permit-admin__card permit-admin__disclosure" open>
                    <summary>View source YAML</summary>
                    <pre class="permit-admin__yaml" dir="ltr">{{ $record->definition }}</pre>
                </details>
                @endunless
            </div>

            <aside class="permit-admin__card permit-admin__stack" aria-label="Publication">
                <h2>Publication</h2>
                @if ($record->published_at)
                    <p class="permit-admin__muted">Published {{ $record->published_at }}. Select this version in Permit Workflow to use it for new applications.</p>
                    <div><a class="secondary-button" href="{{ route('admin.permit-commissioning.show') }}">Open Permit Workflow</a></div>
                @elseif ($token)
                    <p class="permit-admin__notice permit-admin__notice--success">Validation passed. Review the steps and outcomes before publishing.</p>
                    <p class="permit-admin__muted">Publishing makes this version available to select. It does not switch any workflow already in use.</p>
                    <form method="POST" action="{{ route('admin.permit-commissioning.definitions.publish', $record->id) }}">
                        @csrf
                        <input type="hidden" name="token" value="{{ $token }}">
                        <button class="primary-button">Publish workflow definition</button>
                    </form>
                @else
                    <p class="permit-admin__muted">Resolve the validation error in a new version before publishing.</p>
                @endif
            </aside>
        </div>
    </div>
</x-admin::layouts>
