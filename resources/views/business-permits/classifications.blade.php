<x-admin::layouts>
    <x-slot:title>Lines of Business</x-slot:title>
    <div class="permit-admin permit-admin__stack">
        @include('business-permits.admin-nav')
        <a class="permit-admin__back" href="{{ route('admin.permit-commissioning.show') }}">← Permit Workflow</a>
        <div class="permit-admin__heading">
            <div>
                <h1>Lines of Business</h1>
                <p>Maintain the activities applicants can select. Assign questions and fees in their respective commissioning screens.</p>
            </div>
        </div>
        @if (session('status'))<p class="permit-admin__notice permit-admin__notice--success" role="status">{{ session('status') }}</p>@endif
        @if ($errors->any())
            <ul class="permit-admin__notice permit-admin__notice--error" role="alert">
                @foreach ($errors->all() as $message)<li>{{ $message }}</li>@endforeach
            </ul>
        @endif

        <section class="permit-admin__card permit-admin__stack">
            <h2>Classification register</h2>
            <p>Codes are permanent. Retiring a code removes it from new applications and keeps saved application records.</p>
            <div class="permit-admin__table">
                <table class="w-full text-left text-sm">
                    <thead><tr><th scope="col">Code</th><th scope="col">Name</th><th scope="col">Status</th><th scope="col">Actions</th></tr></thead>
                    <tbody>
                        @forelse ($classifications as $classification)
                            <tr>
                                <td>{{ $classification->code }}</td>
                                <td>
                                    <form class="flex items-center gap-2" method="post" action="{{ route('admin.permit-classifications.update', $classification->code) }}">
                                        @csrf @method('PUT')
                                        <input class="control min-w-56 w-full" aria-label="Name for {{ $classification->code }}" name="name" value="{{ $classification->name }}" maxlength="120" required>
                                        <button class="secondary-button" type="submit">Save name</button>
                                    </form>
                                </td>
                                <td>{{ $classification->retired_at ? 'Retired' : 'Active' }}</td>
                                <td>
                                    @unless ($classification->retired_at)
                                        <form method="post" action="{{ route('admin.permit-classifications.retire', $classification->code) }}">
                                            @csrf <button class="secondary-button" type="submit">Retire</button>
                                        </form>
                                    @endunless
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="4" class="permit-admin__empty">No classifications have been added.</td></tr>
                        @endforelse
                    </tbody>
                </table>
                {{ $classifications->links() }}
            </div>
        </section>

        <section class="permit-admin__card permit-admin__stack">
            <h2>Add a line of business</h2>
            <form method="post" action="{{ route('admin.permit-classifications.store') }}" class="permit-admin__stack">
                @csrf
                <div class="permit-admin__fields">
                    <label>Classification code <input class="control" name="code" value="{{ old('code') }}" placeholder="FOOD-RETAIL" maxlength="80" required></label>
                    <label>Display name <input class="control" name="name" value="{{ old('name') }}" maxlength="120" required></label>
                </div>
                <div><button type="submit" class="primary-button">Create classification</button></div>
            </form>
        </section>

        <section class="permit-admin__card permit-admin__stack">
            <h2>Import a workbook</h2>
            <p>Use one row per code. Set the status to active or retired. Rows missing from the workbook stay as they are.</p>
            <a class="permit-admin__back" href="{{ route('admin.permit-classifications.template') }}">Download the Excel template</a>
            <form action="{{ route('admin.permit-classifications.preview') }}" method="post" enctype="multipart/form-data" class="permit-admin__stack">
                @csrf
                <label for="classification-workbook">Lines of Business workbook</label>
                <input id="classification-workbook" type="file" name="workbook" accept=".xlsx" required>
                <div><button type="submit" class="secondary-button">Preview workbook</button></div>
            </form>

            @isset($review)
                <h3>Review proposed changes</h3>
                <div class="permit-admin__table">
                    <table class="w-full text-left text-sm">
                        <thead><tr><th scope="col">Code</th><th scope="col">Current name</th><th scope="col">Workbook name</th><th scope="col">Status after import</th><th scope="col">Change</th></tr></thead>
                        <tbody>
                            @foreach ($review as $change)
                                <tr>
                                    <td>{{ $change['row']['code'] }}</td>
                                    <td>{{ $change['previous']['name'] ?? '—' }}</td>
                                    <td>{{ $change['row']['name'] }}</td>
                                    <td>{{ ucfirst($change['row']['status']) }}</td>
                                    <td>{{ $change['action'] }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                <form action="{{ route('admin.permit-classifications.import') }}" method="post">
                    @csrf
                    <input type="hidden" name="token" value="{{ $token }}">
                    <button type="submit" class="primary-button">Apply reviewed import</button>
                </form>
            @endisset
        </section>
    </div>
</x-admin::layouts>
