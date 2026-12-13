<x-admin::layouts>
    <x-slot:title>Permit staff assignments</x-slot:title>
    <div class="flex max-w-5xl flex-col gap-5 p-6">
        <h1 class="text-2xl font-bold">Permit staff assignments</h1>
        <a class="text-blue-700 underline" href="{{ route('admin.permit-maintenance.offices', ['municipality' => $municipality]) }}">← Permit offices</a>
        <p>A Bagisto role applies to the account across the admin. Office membership grants access to work for that office, subject to the account’s permissions.</p>
        @if (session('status'))<p role="status">{{ session('status') }}</p>@endif
        @foreach ($errors->all() as $error)<p role="alert">{{ $error }}</p>@endforeach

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
                <button class="secondary-button">Show assignments</button>
            </form>
        @elseif ($municipality !== '')
            <p>{{ $municipalities[$municipality] }}</p>
        @else
            <p>Import starter offices from Permit Workflow to set up a municipality.</p>
            @if (bouncer()->hasPermission('permit-commissioning') && bouncer()->hasPermission('settings.roles.create'))
                <a class="text-blue-700 underline" href="{{ route('admin.permit-starters.show') }}">Import starter offices and roles</a>
            @endif
        @endif

        @if ($municipality !== '')
            <section class="flex flex-col gap-3 rounded border p-4">
                <h2 class="font-semibold">Role permissions</h2>
                <p>Expand a role to see the permissions saved in Bagisto.</p>
                @forelse ($roles as $role)
                    <details class="rounded border p-3">
                        <summary class="cursor-pointer font-medium">{{ $role->name }}</summary>
                        @if ($role->permission_type === 'all')
                            <p class="mt-2">Full admin access</p>
                        @elseif (empty($role->permissions))
                            <p class="mt-2">No permissions assigned</p>
                        @else
                            <ul class="mt-2 list-disc space-y-1 pl-5">
                                @foreach ($role->permissions as $permission)
                                    <li>{{ __($permissionLabels[$permission] ?? $permission) }} <code>{{ $permission }}</code></li>
                                @endforeach
                            </ul>
                        @endif
                    </details>
                @empty
                    <p>No assignable roles are available for your account.</p>
                @endforelse
            </section>

            @foreach ($staff as $person)
                <section class="flex flex-col gap-3 rounded border p-4">
                    <h2 class="font-semibold">{{ $person->name }} · {{ $person->status ? 'Active' : 'Inactive' }}</h2>
                    @if (bouncer()->canGrantRole($person->role))
                        <p class="text-sm">Current role: {{ $person->role->name }}</p>
                        <form method="POST" action="{{ route('admin.permit-maintenance.assignments.role', $person->id) }}" class="flex flex-wrap items-end gap-3">
                            @csrf
                            @method('PUT')
                            <input type="hidden" name="municipality" value="{{ $municipality }}">
                            <label class="grid gap-1">Bagisto role
                                <select class="rounded border p-2 dark:bg-gray-900" name="role_id" required>
                                    @foreach ($roles as $role)
                                        <option value="{{ $role->id }}" @selected($person->role_id === $role->id)>{{ $role->name }}</option>
                                    @endforeach
                                </select>
                            </label>
                            <button class="secondary-button">Save role</button>
                        </form>
                        <ul class="flex flex-col gap-2">
                            @foreach ($offices as $office)
                                @php($member = ($memberships[$person->id] ?? collect())->contains('office_id', $office->id))
                                <li>
                                    <form method="POST" action="{{ route('admin.permit-maintenance.assignments.office', $person->id) }}" class="flex flex-wrap items-center gap-3">
                                        @csrf
                                        @method('PUT')
                                        <input type="hidden" name="municipality" value="{{ $municipality }}">
                                        <input type="hidden" name="office_id" value="{{ $office->id }}">
                                        <input type="hidden" name="active" value="{{ $member ? 0 : 1 }}">
                                        <span>{{ $office->name }} · {{ $member ? 'Assigned' : 'Unassigned' }}{{ $office->active ? '' : ' · Office inactive' }}</span>
                                        @if ($member || ($office->active && $person->status))
                                            <button class="secondary-button">{{ $member ? 'Remove membership' : 'Assign membership' }}</button>
                                        @endif
                                    </form>
                                </li>
                            @endforeach
                        </ul>
                    @else
                        <p>Your permissions do not allow changes to this account.</p>
                    @endif
                </section>
            @endforeach
            {{ $staff->links() }}
        @endif
    </div>
</x-admin::layouts>
