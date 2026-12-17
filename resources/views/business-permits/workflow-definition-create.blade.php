<x-admin::layouts>
    <x-slot:title>Create workflow draft</x-slot:title>

    <div class="permit-admin">
        @include('business-permits.admin-nav')
        <div class="permit-admin__heading">
            <div>
                <a class="permit-admin__back" href="{{ route('admin.permit-commissioning.definitions.index') }}">← Workflow definitions</a>
                <h1>Create workflow draft</h1>
                <p>Define the steps, responsible roles, and outcomes for this workflow. Save a draft for review when it is ready.</p>
            </div>
        </div>
        @if ($errors->any())
            <ul class="permit-admin__notice permit-admin__notice--error" role="alert">
                @foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach
            </ul>
        @endif

        <div class="permit-workflow-studio">
            <form method="POST" action="{{ route('admin.permit-commissioning.definitions.store') }}" class="permit-admin__card permit-admin__stack">
                @csrf
                @if ($source)
                    <p class="permit-admin__notice">Based on {{ Str::headline($source->workflow) }} v{{ $source->version }}.</p>
                @endif
                <label for="workflow-municipality">Municipality key
                    <input id="workflow-municipality" name="municipality" value="{{ old('municipality', $municipality) }}" list="workflow-municipalities" required maxlength="64">
                </label>
                <datalist id="workflow-municipalities">
                    @foreach ($municipalities as $key)<option value="{{ $key }}"></option>@endforeach
                </datalist>

                <label for="workflow-yaml">Workflow YAML
                    <textarea id="workflow-yaml" class="permit-admin__yaml" name="yaml" rows="20" maxlength="65536" required spellcheck="false" autocapitalize="off" dir="ltr">{{ old('yaml', $yaml) }}</textarea>
                </label>
                <div id="workflow-monaco" class="permit-workflow-monaco" data-schema="{{ json_encode($editorSchema, JSON_THROW_ON_ERROR) }}" hidden></div>
                <p id="workflow-editor-help" class="permit-admin__muted" hidden>Use Ctrl+Space for suggestions.</p>
                <div><button class="primary-button">Save and review draft</button></div>
            </form>

            @include('business-permits.workflow-diagram')
        </div>

        <details class="permit-admin__card permit-admin__disclosure" @if (! $yaml) open @endif>
            <summary>Workflow templates</summary>
            <div class="permit-admin__stack mt-4">
                <p class="permit-admin__muted">Open a template to load its starting YAML.</p>
                <div class="permit-admin__links">
                    @foreach ($templates as $key => $label)
                        <a href="{{ route('admin.permit-commissioning.definitions.create', ['template' => $key]) }}" @if ($template === $key) aria-current="page" @endif>{{ $label }} <span aria-hidden="true">→</span></a>
                    @endforeach
                    @if (bouncer()->hasPermission('permit-maintenance'))
                        <a href="{{ route('admin.permit-maintenance.offices') }}">Manage municipality offices <span aria-hidden="true">→</span></a>
                    @endif
                </div>
            </div>
        </details>
    </div>
    @push('scripts')
        @if (is_file(public_path('workflow-editor/manifest.json')) && ! \Illuminate\Support\Facades\Vite::isRunningHot())
            @vite('resources/js/permit-workflow-editor.js', 'workflow-editor')
        @endif
    @endpush
</x-admin::layouts>
