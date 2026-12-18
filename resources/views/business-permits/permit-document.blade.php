<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    @php $building = $application->fee_sku === \App\Domain\BusinessPermits\BuildingPermits::SKU; @endphp
    <title>{{ $building ? 'Building Permit' : 'Business permit' }} record</title>
    <style>
        @page { margin: 42px 48px; }
        body { font-family: DejaVu Sans, sans-serif; color: #193048; font-size: 10pt; line-height: 1.5; }
        .topline { border-top: 6px solid #176d72; padding-top: 18px; }
        .eyebrow { font-size: 8pt; letter-spacing: 1.5px; font-weight: bold; color: #397378; text-transform: uppercase; }
        h1 { font-size: 25pt; line-height: 1.1; margin: 8px 0 4px; color: #17314a; }
        .subheading { color: #60717e; margin: 0 0 18px; }
        .notice { border: 1px solid #d2a95c; background: #fff8e9; padding: 10px 12px; color: #674a14; font-size: 9pt; }
        .panel { background: #eff7f6; border-left: 4px solid #176d72; padding: 13px 16px; margin: 22px 0; }
        .panel-label, .label { font-size: 8pt; text-transform: uppercase; letter-spacing: 0.8px; color: #607a80; font-weight: bold; }
        .business { font-size: 17pt; font-weight: bold; margin-top: 2px; overflow-wrap: break-word; }
        h2 { color: #1b4755; font-size: 11pt; border-bottom: 1px solid #d6e3e3; margin: 22px 0 8px; padding-bottom: 6px; }
        table { width: 100%; border-collapse: collapse; table-layout: fixed; }
        td { vertical-align: top; padding: 7px 10px 7px 0; overflow-wrap: break-word; }
        .value { margin-top: 2px; color: #1d3445; }
        .footer { border-top: 1px solid #d6e3e3; margin-top: 25px; padding-top: 10px; color: #60717e; font-size: 8pt; }
    </style>
</head>
<body>
    <div class="topline">
        <div class="eyebrow">Municipal services · {{ $building ? 'Building permits' : 'Business permits' }}</div>
        <h1>{{ $building ? 'Building Permit' : 'Business permit' }}</h1>
        <p class="subheading">{{ $authorization->released_at ? 'Released permit record copy' : 'Authorization-stage preview' }}</p>
    </div>
    <div class="notice"><strong>{{ $authorization->released_at ? 'RECORD COPY' : 'PREVIEW - NOT ISSUED' }}</strong> · This document summarizes recorded information. It is not the signed municipal permit and does not establish permit validity.</div>
    <div class="panel"><div class="panel-label">{{ $building ? 'Project name' : 'Business name' }}</div><div class="business">{{ $application->business_name }}</div></div>
    <h2>{{ $building ? 'Project details' : 'Business details' }}</h2>
    <table><tr><td><div class="label">Owner or representative</div><div class="value">{{ $application->owner_name }}</div></td><td><div class="label">{{ $building ? 'Service' : 'Lines of business' }}</div><div class="value">@foreach ($businessLines as $line)<div>{{ $line }}</div>@endforeach</div></td></tr>
    <tr><td><div class="label">{{ $building ? 'Project site' : 'Business address' }}</div><div class="value">{{ $application->business_address }}</div></td><td><div class="label">{{ $building ? 'Proposed work' : 'Nature of business' }}</div><div class="value">{{ $application->nature_of_business }}</div></td></tr></table>
    <h2>Municipal records</h2>
    <table><tr><td><div class="label">Permit number</div><div class="value">{{ $authorization->permit_number ?? 'Not yet recorded' }}</div></td><td><div class="label">Official receipt</div><div class="value">@if (count($receipts) === 1){{ $receipt->receipt_number }} · {{ $receipt->receipt_date }}@else See receipt references below @endif</div></td></tr>
    <tr><td><div class="label">Authorization reference</div><div class="value">{{ $authorization->authorization_reference }}</div></td><td><div class="label">Release status</div><div class="value">{{ $authorization->released_at ? 'Recorded as released' : 'Not yet released' }}</div></td></tr></table>
    @if (count($receipts) > 1)
        <div class="label">Official receipt references</div>
        @foreach ($receipts as $entry)
            <div>{{ \App\Domain\BusinessPermits\ReceiptGroups::label($entry->receipt_group) }} · {{ $entry->receipt_number }} · {{ $entry->receipt_date }}</div>
        @endforeach
    @endif
    <div class="footer">Issuance date, validity dates, municipal signatory and official permit document are not recorded here. Please contact the issuing office for the signed permit.</div>
</body>
</html>
