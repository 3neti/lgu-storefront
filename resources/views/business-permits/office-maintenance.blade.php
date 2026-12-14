<x-admin::layouts>
    <x-slot:title>Permit offices</x-slot:title>
    <div class="permit-admin">
        @include('business-permits.admin-nav')

        <h1 class="permit-admin__title">Permit offices</h1>
        @if (bouncer()->hasPermission('settings.users.edit'))
            <a class="permit-admin__back" href="{{ route('admin.permit-maintenance.assignments', ['municipality' => $municipality]) }}">Staff assignments</a>
        @endif
        @if (session('status'))<p role="status" class="permit-admin__notice permit-admin__notice--success">{{ session('status') }}</p>@endif
        @foreach ($errors->all() as $error)<p role="alert" class="permit-admin__notice permit-admin__notice--error">{{ $error }}</p>@endforeach

        @if (count($municipalities) > 1)
            <form method="GET" class="flex flex-wrap items-end gap-3">
                <label class="grid gap-1">Municipality
                    <select class="rounded border p-2 dark:bg-gray-900" name="municipality" required>
                        <option value="">Choose a municipality</option>
                        @foreach ($municipalities as $key => $name)
                            <option value="{{ $key }}" @selected($municipality === $key)>{{ $name }}</option>
                        @endforeach
                    </select>
                </label>
                <button class="secondary-button">Show offices</button>
                @if (bouncer()->hasPermission('permit-commissioning') && bouncer()->hasPermission('settings.roles.create'))
                    <a class="permit-admin__master" href="{{ route('admin.permit-starters.show') }}">Import offices for a municipality</a>
                @endif
            </form>
        @elseif ($municipality !== '')
            <p>{{ $municipalities[$municipality] }}</p>
        @else
            <p>Import starter offices from Permit Workflow to set up a municipality.</p>
            @if (bouncer()->hasPermission('permit-commissioning') && bouncer()->hasPermission('settings.roles.create'))
                <a class="permit-admin__back" href="{{ route('admin.permit-starters.show') }}">Import starter offices and roles</a>
            @endif
        @endif

        @if ($municipality !== '')
            <form method="POST" action="{{ route('admin.permit-maintenance.offices.create') }}" class="permit-admin__card flex flex-wrap items-end gap-3">
                @csrf
                <input type="hidden" name="municipality" value="{{ $municipality }}">
                <label class="grid gap-1">Office code <input class="rounded border p-2 dark:bg-gray-900" name="code" required maxlength="64"></label>
                <label class="grid gap-1" style="flex: 1 1 28rem; min-width: 0">Office name
                    <input class="w-full rounded border p-2 dark:bg-gray-900" name="name" required maxlength="255">
                </label>
                <button class="primary-button">Add office</button>
            </form>
            @forelse ($offices as $office)
                <form method="POST" action="{{ route('admin.permit-maintenance.offices.update', $office->id) }}" class="permit-admin__card flex flex-wrap items-end gap-3">
                    @csrf
                    @method('PUT')
                    <input type="hidden" name="municipality" value="{{ $municipality }}">
                    <label class="grid gap-1" style="flex: 1 1 28rem; min-width: 0">{{ $office->code }} · Office name
                        <input class="w-full rounded border p-2 dark:bg-gray-900" name="name" value="{{ $office->name }}" required maxlength="255">
                    </label>
                    <label class="grid gap-1">Status
                        <select class="rounded border p-2 dark:bg-gray-900" name="active">
                            <option value="1" @selected($office->active)>Active</option>
                            <option value="0" @selected(!$office->active)>Inactive</option>
                        </select>
                    </label>
                    <button class="secondary-button">Save office</button>
                </form>
                @if ($office->code === 'engineering' && bouncer()->hasPermission('settings.users.edit'))
                    <form method="POST" action="{{ route('admin.permit-maintenance.offices.delegation', $office->id) }}" class="permit-admin__card flex flex-wrap items-end gap-3">
                        @csrf
                        @method('PUT')
                        <input type="hidden" name="municipality" value="{{ $municipality }}">
                        <label>Site-visit delegate when Engineering is unstaffed
                            <select name="admin_id">
                                <option value="">No delegate</option>
                                @foreach ($staff as $person)
                                    <option value="{{ $person->id }}" @selected(($delegations[$office->id]->admin_id ?? null) === $person->id)>{{ $person->name }}</option>
                                @endforeach
                            </select>
                        </label>
                        <label>Authority reference <input name="reference" value="{{ $delegations[$office->id]->authority_reference ?? '' }}" maxlength="255"></label>
                        <button class="secondary-button">Save delegation</button>
                        @if (bouncer()->hasPermission('settings.users'))
                            <a class="permit-admin__master" href="{{ route('admin.settings.users.index') }}">Manage staff accounts</a>
                        @endif
                    </form>
                @endif
            @empty
                <p>No offices have been added for this municipality.</p>
            @endforelse
            {{ $offices->links() }}
        @endif
    </div>
</x-admin::layouts>
