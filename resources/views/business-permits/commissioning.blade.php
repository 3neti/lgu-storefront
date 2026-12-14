<x-admin::layouts>
    <x-slot:title>Permit Workflow</x-slot:title>

    <div class="flex max-w-5xl flex-col gap-5 p-6">
        <div>
            <h1 class="text-2xl font-bold">Permit Workflow</h1>
            <a class="text-blue-700 underline" href="{{ route('admin.permit-commissioning.rule-preview') }}">Preview inherited rules</a>
            @if (bouncer()->hasPermission('permit-maintenance'))
                <a class="text-blue-700 underline" href="{{ route('admin.permit-maintenance.offices') }}">Offices and staff assignments</a>
            @endif
            @if (bouncer()->hasPermission('settings.roles.create'))
                <a class="text-blue-700 underline" href="{{ route('admin.permit-starters.show') }}">Import starter offices and roles</a>
            @endif
            <p class="mt-1 text-sm">Choose who handles new applications. Staff sign-ins and account counts never switch the mode.</p>
        </div>

        @if (session('status'))
            <p role="status">{{ session('status') }}</p>
        @endif
        @if ($errors->any())
            <ul role="alert" class="rounded-lg bg-red-50 p-4 text-red-800">
                @foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach
            </ul>
        @endif

        <section class="rounded-xl border p-4">
            <h2 class="font-semibold">Published settings</h2>
            @if ($published)
                <p>Default: {{ $modes[$published['default']['mode']] }} · Definition #{{ $published['default']['definition_id'] }}</p>
                <ul>
                    @foreach ($published['overrides'] as $sku => $selection)
                        <li>{{ $sku }} · {{ $modes[$selection['mode']] }} · Definition #{{ $selection['definition_id'] }}</li>
                    @endforeach
                </ul>
            @else
                <p>No commissioning settings have been published.</p>
            @endif
        </section>

        @if ($draft)
            <section class="rounded-xl border p-4">
                <h2 class="font-semibold">Review draft</h2>
                <p>Default: {{ $modes[$draft['default']['mode']] }} · Definition #{{ $draft['default']['definition_id'] }}</p>
                <ul>
                    @foreach ($draft['overrides'] as $sku => $selection)
                        <li>{{ $sku }} · {{ $modes[$selection['mode']] }} · Definition #{{ $selection['definition_id'] }}</li>
                    @endforeach
                </ul>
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

        <form class="flex flex-col gap-4 rounded-xl border p-4" method="POST" action="{{ route('admin.permit-commissioning.review') }}">
            @csrf
            @php($editing = $draft ?? $published ?? ['default' => ['mode' => '', 'definition_id' => 0], 'overrides' => []])
            @foreach (['default' => 'Municipality default'] + array_combine($skus, $skus) as $key => $label)
                @php($selection = $key === 'default' ? $editing['default'] : ($editing['overrides'][$key] ?? []))
                @php($field = $key === 'default' ? 'default' : 'overrides['.$key.']')
                <fieldset class="grid gap-3 border-b pb-3 sm:grid-cols-2">
                    <legend class="font-semibold">{{ $label }}</legend>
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
            @endforeach
            <div><button class="primary-button">Review workflow settings</button></div>
        </form>
    </div>
</x-admin::layouts>
