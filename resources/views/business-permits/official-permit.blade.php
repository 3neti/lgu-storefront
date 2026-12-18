<!doctype html>
<html lang="en">
<head><meta charset="utf-8"><title>{{ $template['heading'] }}</title>
<style>
@page { margin: 38px 50px; } body { font-family: DejaVu Sans, sans-serif; color: #192e40; font-size: 10pt; line-height: 1.45; }
.border { border: 2px solid #31676b; padding: 28px 30px; } .center { text-align: center; } .eyebrow { font-size: 8pt; letter-spacing: 2px; color: #386d6e; text-transform: uppercase; } h1 { font-size: 23pt; margin: 10px 0 5px; color: #17384a; } .rule { border-top: 2px solid #a58b54; margin: 14px 0 20px; } .statement { text-align: center; margin: 16px 0; } .name { text-align: center; font-size: 18pt; font-weight: bold; overflow-wrap: break-word; } .name-label { text-align: center; font-size: 8pt; color: #526a70; text-transform: uppercase; } table { border-collapse: collapse; width: 100%; table-layout: fixed; margin: 12px 0; } td { padding: 8px 10px 8px 0; vertical-align: top; overflow-wrap: break-word; } .label { font-size: 8pt; text-transform: uppercase; color: #597376; font-weight: bold; } .value { padding-top: 3px; } .sign { margin-top: 38px; text-align: right; } .sign-box { width: 220px; display: inline-block; text-align: center; border-top: 1px solid #4b5f60; padding-top: 5px; } .note { font-size: 8pt; color: #607579; margin-top: 18px; }
</style></head>
<body><div class="border">
    <div class="center"><div class="eyebrow">{{ $template['municipality'] }}</div><h1>{{ $template['heading'] }}</h1><div>Permit No. {{ $details['permit_number'] }}</div></div>
    <div class="rule"></div>
    @php $building = \App\Domain\BusinessPermits\BuildingPermits::forSku($application->fee_sku); @endphp
    <p class="statement">{{ $template['statement'] }}</p>
    @if ($priorPermitNumber !== null)
        <div class="center">Prior permit No. {{ $priorPermitNumber }}</div>
    @endif
    <div class="name">{{ $application->business_name }}</div><div class="name-label">{{ $building ? 'Project name' : 'Business name' }}</div>
    <table><tr><td><div class="label">Owner or representative</div><div class="value">{{ $application->owner_name }}</div></td><td><div class="label">{{ $building ? 'Service' : 'Lines of business' }}</div><div class="value">@foreach ($businessLines as $line)<div>{{ $line }}</div>@endforeach</div></td></tr>
    <tr><td><div class="label">{{ $building ? 'Project site' : 'Business address' }}</div><div class="value">{{ $application->business_address }}</div></td><td><div class="label">{{ $building ? 'Proposed work' : 'Nature of business' }}</div><div class="value">{{ $application->nature_of_business }}</div></td></tr>
    <tr><td><div class="label">Date issued</div><div class="value">{{ $details['issued_on'] }}</div></td><td><div class="label">Validity</div><div class="value">{{ $details['valid_from'] }} to {{ $details['valid_until'] }}</div></td></tr>
    <tr><td><div class="label">Official receipt</div><div class="value">@if (count($receipts) === 1){{ $receipt->receipt_number }} · {{ $receipt->receipt_date }}@else See receipt references below @endif</div></td><td><div class="label">Authorization reference</div><div class="value">{{ $authorization->authorization_reference }}</div></td></tr></table>
    @if (count($receipts) > 1)
        <div class="label">Official receipt references</div>
        @foreach ($receipts as $entry)
            <div>{{ \App\Domain\BusinessPermits\ReceiptGroups::label($entry->receipt_group) }} · {{ $entry->receipt_number }} · {{ $entry->receipt_date }}</div>
        @endforeach
    @endif
    @if ($buildingTreasuryCorrection ?? null)
        <div class="label">Treasury correction</div>
        <div>{{ ucfirst($buildingTreasuryCorrection['disposition']) }} · {{ $buildingTreasuryCorrection['reference'] }} · Reconciled total PHP {{ number_format($buildingTreasuryCorrection['revised_minor'] / 100, 2) }}</div>
    @endif
    <div class="sign"><div class="sign-box"><strong>{{ $details['signatory_name'] }}</strong><br>{{ $details['signatory_title'] }}</div></div>
    <div class="note">Signature of the municipal signatory is required. This document does not contain a digital signature.</div>
    <table style="margin: 10px 0 0"><tr><td style="width: 95px; padding: 0"><img src="data:image/svg+xml;base64,{{ $verificationQr }}" width="90" height="90" alt="Verification QR code"></td><td style="vertical-align: middle; padding-left: 10px"><div class="label">Verify after release</div><div class="note" style="margin-top: 4px; overflow-wrap: break-word">{{ $verificationUrl }}</div></td></tr></table>
</div></body></html>
