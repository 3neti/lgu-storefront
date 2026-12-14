<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>Official receipt copy</title>
    <style>
        body { font: 13pt DejaVu Sans, sans-serif; margin: 32pt; color: #17283d; }
        h1 { font-size: 24pt; }
        dt { font-weight: bold; }
        dd { margin: 3pt 0 12pt; }
    </style>
</head>
<body>
    <h1>Official receipt copy</h1>
    <p>Digital copy of the official receipt details recorded by Municipal Treasury.</p>
    <dl>
        <dt>Official receipt number</dt><dd>{{ $receipt->receipt_number }}</dd>
        <dt>Receipt date</dt><dd>{{ $receipt->receipt_date }}</dd>
        <dt>Received from</dt><dd>{{ $assessment['owner_name'] }}</dd>
        <dt>Business</dt><dd>{{ $assessment['business_name'] }}</dd>
        <dt>Business classification</dt><dd>{{ $assessment['fee_name'] }}</dd>
        <dt>Amount received</dt><dd>{{ $receipt->currency }} {{ $amount }}</dd>
    </dl>
</body>
</html>
