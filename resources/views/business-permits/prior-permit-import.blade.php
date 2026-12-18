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
            <p>Use the header below. Enter dates as YYYY-MM-DD and separate Lines of Business codes with a pipe (|). Use a municipal register reference that staff can verify. Leave the email blank if it is unknown. Rows without a verified account go to Pending matches.</p>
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
                <h2>Review prior permits</h2>
                <div class="permit-admin__table">
                    <table>
                        <thead><tr><th>Permit</th><th>Municipal record</th><th>Customer match</th><th>Business activities</th></tr></thead>
                        <tbody>
                            @foreach ($rows as $row)
                                <tr>
                                    <td>{{ $row['permit_number'] }}<br>Issued {{ $row['issued_on'] }} · Valid until {{ $row['valid_until'] }}</td>
                                    <td>{{ $row['business_name'] }} · {{ $row['owner_name'] }}<br>{{ $row['business_address'] }}<br>{{ $row['source_reference'] }}</td>
                                    <td>
                                        @if ($row['customer_id'])
                                            {{ $row['customer_name'] }}<br>{{ $row['customer_email'] }} · Account #{{ $row['customer_id'] }}
                                        @else
                                            <strong>Pending match</strong><br>{{ $row['customer_email'] ?: 'Email unavailable' }}
                                        @endif
                                    </td>
                                    <td>{{ implode(', ', $row['activities']) }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                <label><input type="checkbox" name="confirmed" value="1" required> I verified the permit records and any customer matches shown above.</label>
                <div><button type="submit" class="primary-button">Import prior permits</button></div>
            </form>
        @endisset
        @isset($matchPermit)
            <form method="POST" action="{{ route('admin.permit-commissioning.prior-permits.match.approve', $matchPermit->id) }}" class="permit-admin__card permit-admin__stack">
                @csrf
                <input type="hidden" name="token" value="{{ $matchToken }}">
                <h2>Review customer match</h2>
                <p>Permit {{ $matchPermit->permit_number }} · {{ $matchPermit->source_reference }}</p>
                <p>{{ $matchCustomer->first_name }} {{ $matchCustomer->last_name }} · {{ $matchCustomer->email }} · Account #{{ $matchCustomer->id }}</p>
                <label><input type="checkbox" name="confirmed" value="1" required> I verified that this account belongs to the permit holder or authorized representative.</label>
                <div><button type="submit" class="primary-button">Approve customer match</button></div>
            </form>
        @endisset
        <section id="pending-matches" class="permit-admin__card permit-admin__stack" aria-labelledby="pending-matches-title">
            <h2 id="pending-matches-title">Pending matches</h2>
            @if ($pendingPermits->isNotEmpty())
                <p>Use the municipal record to verify an account before making the permit available for renewal.</p>
                <div class="permit-admin__table">
                    <table>
                        <thead><tr><th scope="col">Permit</th><th scope="col">Municipal record</th><th scope="col">Customer lookup</th></tr></thead>
                        <tbody>
                            @foreach ($pendingPermits as $pending)
                                @php $details = json_decode($pending->details, true, flags: JSON_THROW_ON_ERROR); @endphp
                                <tr>
                                    <th scope="row">{{ $pending->permit_number }}</th>
                                    <td>{{ $details['business_name'] }} · {{ $details['owner_name'] }}<br>{{ $details['business_address'] }}<br>{{ $pending->source_reference }}</td>
                                    <td>
                                        <form method="POST" action="{{ route('admin.permit-commissioning.prior-permits.match.preview', $pending->id) }}" class="permit-admin__stack">
                                            @csrf
                                            <label for="match-email-{{ $pending->id }}">Verified account email</label>
                                            <input id="match-email-{{ $pending->id }}" type="email" name="customer_email" value="{{ $pending->register_email }}" maxlength="255" required>
                                            <div><button type="submit" class="secondary-button">Review customer</button></div>
                                        </form>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                {{ $pendingPermits->links() }}
            @else
                <p>No permits are waiting for a customer match.</p>
            @endif
        </section>
        @if ($recentMatches->isNotEmpty())
            <section class="permit-admin__card permit-admin__stack" aria-labelledby="recent-matches-title">
                <h2 id="recent-matches-title">Recent match approvals</h2>
                <div class="permit-admin__table">
                    <table>
                        <thead><tr><th scope="col">Permit</th><th scope="col">Imported by</th><th scope="col">Match approved by</th><th scope="col">Approved at</th></tr></thead>
                        <tbody>
                            @foreach ($recentMatches as $match)
                                <tr>
                                    <th scope="row">{{ $match->permit_number }}</th>
                                    <td>{{ $match->importer_name ?? 'Admin #'.$match->imported_by }}</td>
                                    <td>{{ $match->reviewer_name ?? 'Admin #'.$match->matched_by }}</td>
                                    <td>{{ $match->matched_at }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </section>
        @endif
    </div>
</x-admin::layouts>
