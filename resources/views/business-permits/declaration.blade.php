@push('styles')
    <link rel="stylesheet" href="{{ asset('themes/municipal-storefront.css') }}">
    <style>
        .permit-sheet { max-width: 52rem; margin: auto; padding: clamp(1rem, 5vw, 3rem); background: white; border: 1px solid #bfcfc7; color: #18343a; }
        .permit-sheet header { text-align: center; border-bottom: 3px double #456963; padding-bottom: 1rem; }
        .permit-sheet h1 { font: bold clamp(1.35rem, 4vw, 2rem) Georgia, serif; }
        .permit-sheet h2 { font: bold 1.15rem Georgia, serif; margin: 1.4rem 0 .5rem; }
        .permit-sheet dl { display: grid; grid-template-columns: repeat(auto-fit, minmax(min(100%, 15rem), 1fr)); }
        .permit-sheet dl div { padding: .6rem; border: 1px solid #cbd8d2; overflow-wrap: anywhere; }
        .permit-sheet dt { font-size: .85rem; font-weight: 600; }
        .permit-sheet dd { margin: .25rem 0 0; }
        .permit-signature { display: block; width: 100%; max-width: 37.5rem; height: auto; margin: .75rem 0; border: 1px dashed #547b72; touch-action: none; background: #f9fbfa; }
        .permit-sheet form button { margin: .75rem .5rem 0 0; }
    </style>
@endpush

<x-shop::layouts :has-header="false" :has-feature="false" :has-footer="false">
    <x-slot:title>Review business permit application</x-slot:title>
    <main class="civic-detail">
        <article class="permit-sheet">
            <a class="civic-detail__back" href="{{ route('business-permits.edit', $application) }}">← Edit application</a>
            <header>
                <p>Municipal Services</p>
                <h1>{{ isset($declaration['renewal']) ? 'Application for Business Permit Renewal' : 'Application for Business Permit' }}</h1>
                <p>Review your application before signing and submitting it.</p>
            </header>

            @if ($errors->any())
                <ul class="civic-application__error" role="alert">
                    @foreach ($errors->all() as $error)
                        <li>{{ $error }}</li>
                    @endforeach
                </ul>
            @endif

            <h2>Business and applicant details</h2>
            <dl>
                @foreach (\App\Domain\BusinessPermits\PermitDeclaration::DETAILS as $field => $label)
                    <div><dt>{{ $label }}</dt><dd>{{ $declaration['details'][$field] }}</dd></div>
                @endforeach
            </dl>

            <h2>Lines of business</h2>
            <dl>
                <div><dt>{{ $declaration['sku'] }}</dt><dd>{{ $declaration['classification'] }}</dd></div>
                @if ($declaration['second_business'])
                    <div><dt>{{ $declaration['second_business'] }}</dt><dd>{{ $declaration['second_label'] }}</dd></div>
                @endif
            </dl>

            @if ($renewal = $declaration['renewal'] ?? null)
                <h2>Prior permit and declared gross receipts</h2>
                <dl>
                    <dt>Prior permit number</dt><dd>{{ $renewal['permit_number'] }}</dd>
                    <dt>Receipts year</dt><dd>{{ $renewal['receipts_year'] }}</dd>
                    @if (isset($renewal['activities']))
                        @foreach ($renewal['activities'] as $sku => $label)
                            <dt>Declared gross receipts for {{ $label }}</dt><dd>₱{{ number_format($renewal['activity_receipts_minor'][$sku] / 100, 2) }}</dd>
                        @endforeach
                    @else
                        <dt>Declared gross receipts</dt><dd>₱{{ number_format($renewal['declared_receipts_minor'] / 100, 2) }}</dd>
                    @endif
                </dl>
            @endif
            <h2>Application answers</h2>
            <dl>
                @foreach ($declaration['questions'] as $key => $question)
                    @php $answer = $declaration['answers'][$key] ?? null; @endphp
                    <div>
                        <dt>{{ $question['label'] }}</dt>
                        @php
                            $display = $answer === null ? 'Unanswered' : ($question['type'] === 'boolean' ? ucfirst($answer) : $answer);
                            if ($answer !== null && $question['units']) {
                                $display .= ' '.$question['units'];
                            }
                        @endphp
                        <dd>{{ $display }}</dd>
                    </div>
                @endforeach
                @if ($declaration['premises_altered'] !== null && ! isset($declaration['questions']['premises_altered']))
                    <div><dt>Premises altered</dt><dd>{{ ucfirst($declaration['premises_altered']) }}</dd></div>
                @endif
            </dl>

            <h2>Applicant declaration and signature</h2>
            <form id="permit-declaration-form" method="post" @if ($supportingDocuments) enctype="multipart/form-data" @endif action="{{ route('business-permits.submit', $application) }}">
                @csrf

                @if ($supportingDocuments)
                    <fieldset id="permit-supporting-documents">
                        <legend>Supporting documents</legend>
                        <p>Attach both sample PDFs for this rehearsal. Each file can be up to 512 KB.</p>
                        @foreach ($supportingDocuments as $key => $label)
                            <div>
                                <label for="permit-document-{{ $key }}">{{ $label }}</label>
                                <input id="permit-document-{{ $key }}" type="file" name="supporting_documents[{{ $key }}]" accept="application/pdf,.pdf" required>
                            </div>
                        @endforeach
                    </fieldset>
                @endif
                <input type="hidden" name="review_token" value="{{ $reviewToken }}">
                @if ($declaration['second_business'])
                    <input type="hidden" name="second_business" value="{{ $declaration['second_business'] }}">
                @endif
                @if ($declaration['premises_altered'] !== null)
                    <input type="hidden" name="premises_altered" value="{{ $declaration['premises_altered'] }}">
                @endif
                <label><input type="checkbox" name="undertaking" value="1" required> {{ $declaration['undertaking'] }}</label>
                <p id="signature-instructions">Draw your signature with a mouse, trackpad, or touchscreen.</p>
                <canvas id="permit-signature" class="permit-signature" width="600" height="200" aria-label="Signature pad" aria-describedby="signature-instructions"></canvas>
                <input type="hidden" name="signature">
                <p id="signature-error" role="alert" hidden>Draw your signature before submitting.</p>
                <button type="button" id="signature-clear" class="civic-button">Clear signature</button>
                <button type="submit" class="civic-button">Sign and submit</button>
            </form>
        </article>
    </main>

    @push('scripts')
        <script>
            // Bagisto mounts Vue on DOMContentLoaded and replaces the form nodes.
            window.addEventListener('load', () => {
                const form = document.getElementById('permit-declaration-form');
                const canvas = document.getElementById('permit-signature');
                const context = canvas.getContext('2d');
                const error = document.getElementById('signature-error');
                let pointer = null;
                let drawn = false;
                context.lineWidth = 2.5;
                context.lineCap = 'round';
                context.lineJoin = 'round';
                context.strokeStyle = '#182e3c';

                const position = (event) => {
                    const bounds = canvas.getBoundingClientRect();
                    return [(event.clientX - bounds.left) * canvas.width / bounds.width,
                        (event.clientY - bounds.top) * canvas.height / bounds.height];
                };

                canvas.addEventListener('pointerdown', (event) => {
                    if (pointer !== null || event.button !== 0) return;
                    pointer = event.pointerId;
                    canvas.setPointerCapture(pointer);
                    context.beginPath();
                    context.moveTo(...position(event));
                });
                canvas.addEventListener('pointermove', (event) => {
                    if (event.pointerId !== pointer) return;
                    context.lineTo(...position(event));
                    context.stroke();
                    drawn = true;
                    error.hidden = true;
                });
                canvas.addEventListener('lostpointercapture', (event) => {
                    if (event.pointerId === pointer) pointer = null;
                });
                document.getElementById('signature-clear').addEventListener('click', () => {
                    context.clearRect(0, 0, canvas.width, canvas.height);
                    drawn = false;
                    error.hidden = true;
                });
                form.addEventListener('submit', (event) => {
                    if (!drawn) {
                        event.preventDefault();
                        error.hidden = false;
                        return;
                    }
                    form.elements.signature.value = canvas.toDataURL('image/png');
                });
            });
        </script>
    @endpush
</x-shop::layouts>
