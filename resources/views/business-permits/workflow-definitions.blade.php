<x-admin::layouts>
    <x-slot:title>Workflow definitions</x-slot:title>

    <div class="permit-admin">
        @include('business-permits.admin-nav')
        <div class="permit-admin__heading">
            <div>
                <a class="permit-admin__back" href="{{ route('admin.permit-commissioning.show') }}">← Permit Workflow</a>
                <h1>Workflow definitions</h1>
                <p>Publish a version here, then select it in Permit Workflow when you’re ready to use it.</p>
            </div>
            <a class="primary-button" href="{{ route('admin.permit-commissioning.definitions.create') }}">Create YAML draft</a>
        </div>
        <div class="permit-admin__table">
            <table>
                <thead>
                    <tr><th scope="col">Municipality</th><th scope="col">Workflow</th><th scope="col">Version</th><th scope="col">Status</th><th scope="col">Action</th></tr>
                </thead>
                <tbody>
                    @forelse ($definitions as $record)
                        <tr>
                            <td>{{ Str::headline($record->municipality_key) }}</td>
                            <td>{{ Str::headline($record->workflow) }}</td>
                            <td>v{{ $record->version }} · #{{ $record->id }}</td>
                            <td><span class="permit-admin__pill {{ $record->published_at ? 'permit-admin__pill--success' : 'permit-admin__pill--warning' }}">{{ $record->published_at ? 'Published' : 'Draft' }}</span></td>
                            <td><a href="{{ route('admin.permit-commissioning.definitions.show', $record->id) }}">{{ $record->published_at ? 'View version' : 'Review draft' }}</a></td>
                        </tr>
                    @empty
                        <tr><td colspan="5" class="permit-admin__empty">No workflow definitions yet.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        {{ $definitions->links() }}
    </div>
</x-admin::layouts>
