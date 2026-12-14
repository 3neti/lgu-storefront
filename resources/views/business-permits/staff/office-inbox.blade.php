<x-admin::layouts>
    <x-slot:title>Permit office inbox</x-slot:title>

    <div class="permit-admin">
        @include('business-permits.admin-nav')
        <div class="permit-admin__heading">
            <div>
                <h1>Permit office inbox</h1>
                <p>Applications waiting for your office outcome or post-payment certification.</p>
            </div>
            <span class="permit-admin__pill">{{ $work->count() }} open {{ Str::plural('task', $work->count()) }}</span>
        </div>

        <div class="permit-admin__table">
            @if ($work->isEmpty())
                <p class="permit-admin__empty">No office tasks are assigned to you.</p>
            @else
                <table>
                    <thead><tr><th scope="col">Application and office</th><th scope="col">Required action</th><th scope="col">Application ID</th></tr></thead>
                    <tbody>
                        @foreach ($work as $item)
                            <tr>
                                <td><a href="{{ route('admin.business-permits.offices', $item->application_id) }}">{{ $item->business_name }} · {{ $item->office_name }}@if ($item->action === 'certify_office_work') · Certification @endif</a></td>
                                <td><span class="permit-admin__pill">{{ $item->action === 'certify_office_work' ? 'Certify office work' : 'Record office outcome' }}</span></td>
                                <td>#{{ $item->application_id }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            @endif
        </div>
    </div>
</x-admin::layouts>
