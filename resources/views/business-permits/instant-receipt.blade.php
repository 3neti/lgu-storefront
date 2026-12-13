<!doctype html>
<html lang="en"><meta charset="utf-8"><title>{{ $policy['receipt_heading'] }}</title>
<body>
    <h1>{{ $policy['receipt_heading'] }}</h1>
    <p>{{ $policy['municipality'] }}</p>
    <p>Receipt number {{ $stock->number }} · {{ $today }}</p>
    <p>Received from {{ $application->owner_name }} for {{ $application->business_name }}</p>
    <p>{{ $application->fee_name }}</p>
    <p>Amount received: PHP {{ $amount }}</p>
</body></html>
