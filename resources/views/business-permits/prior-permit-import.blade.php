<x-admin::layouts>
    <x-slot:title>Import prior permits</x-slot:title>
    <div class="permit-admin">
        @include('business-permits.admin-nav')
        <div class="permit-admin__heading">
            <div>
                <a class="permit-admin__back" href="{{ route('admin.permit-commissioning.guide') }}#renewal-readiness">← Renewal readiness</a>
                <h1>Import prior permits</h1>
                <p>Match permits from the municipal register to verified customer accounts so applicants can renew from My applications.</p>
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
        <form method="POST" enctype="multipart/form-data" action="{{ route('admin.permit-commissioning.prior-permits.preview') }}" class="permit-admin__card permit-admin__stack">
            @csrf
            <h2>Preview a CSV</h2>
            <p>Use the header below. Enter dates as YYYY-MM-DD and separate Lines of Business codes with a pipe (|). Use a municipal register reference that staff can verify.</p>
            <div class="overflow-auto"><code>{{ implode(',', $columns) }}</code></div>
            <a class="permit-admin__master" href="{{ route('admin.permit-classifications.index') }}">Look up Lines of Business codes</a>
            <label for="prior-permits">Prior permits CSV</label>
            <input id="prior-permits" name="permits" type="file" accept=".csv,text/csv" required>
            <div><button type="submit" class="secondary-button">Preview matches</button></div>
        </form>
        @isset($rows)
            <form method="POST" action="{{ route('admin.permit-commissioning.prior-permits.apply') }}" class="permit-admin__card permit-admin__stack">
                @csrf
                <input type="hidden" name="token" value="{{ $token }}">
                <h2>Review matched permits</h2>
                <div class="permit-admin__table">
                    <table>
                        <thead><tr><th>Permit</th><th>Municipal record</th><th>Matched customer</th><th>Business activities</th></tr></thead>
                        <tbody>
                            @foreach ($rows as $row)
                                <tr>
                                    <td>{{ $row['permit_number'] }}<br>Issued {{ $row['issued_on'] }} · Valid until {{ $row['valid_until'] }}</td>
                                    <td>{{ $row['business_name'] }} · {{ $row['owner_name'] }}<br>{{ $row['business_address'] }}<br>{{ $row['source_reference'] }}</td>
                                    <td>{{ $row['customer_name'] }}<br>{{ $row['customer_email'] }} · Account #{{ $row['customer_id'] }}</td>
                                    <td>{{ implode(', ', $row['activities']) }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                <label><input type="checkbox" name="confirmed" value="1" required> I verified each permit and its matched customer against the municipal record.</label>
                <div><button type="submit" class="primary-button">Import verified permits</button></div>
            </form>
        @endisset
    </div>
</x-admin::layouts>
