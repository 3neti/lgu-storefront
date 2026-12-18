@push('styles')
    <link rel="stylesheet" href="{{ asset('themes/municipal-storefront.css') }}">
@endpush
<x-shop::layouts :has-header="false" :has-feature="false" :has-footer="false">
    <x-slot:title>Business permit application | Municipal services</x-slot:title>
    @php
        $requiresSignature = $application->question_revision_id || $application->isRenewal();
        $building = \App\Domain\BusinessPermits\BuildingPermits::forSku($application->fee_sku);
    @endphp
    <div class="civic-site">
        <header class="civic-header"><a class="civic-brand" href="{{ route('shop.home.index') }}"><span class="civic-mark">▦</span><span>Municipal<span>Services</span><small>YOUR LOCAL GOVERNMENT ONLINE</small></span></a><nav aria-label="Main navigation"><a href="{{ route('shop.home.index') }}#fee-catalogue">Fee catalogue</a><a href="{{ route('business-permits.index') }}">My applications</a></nav></header>
        <div class="civic-detail"><div class="civic-container civic-application">
            <a class="civic-detail__back" href="{{ route('business-permits.index') }}">← My applications</a>
            <span class="civic-label">{{ $building ? strtoupper($building::NAME).' APPLICATION' : 'BUSINESS PERMIT APPLICATION' }}</span>
            <h1>{{ $building ? $building::NAME.' application' : ($application->isRenewal() ? 'Business permit renewal' : ($application->exists ? 'Continue your application' : 'Start your application')) }}</h1>
            <p class="civic-application__intro">{{ ! $application->exists || $application->isEditable() ? 'Add your details and save before submitting.' : 'Your application is available to view.' }}</p>
            @if (session('status'))<div class="civic-application__success" role="status">{{ session('status') }}</div>@endif
            @if ($errors->any())<div class="civic-application__error" role="alert"><strong>Please review the following:</strong><ul>@foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>@endif
            @if (($correction ?? null) && $application->status === \App\Domain\BusinessPermits\ApplicationStatus::ChangesRequested)<div class="civic-application__error"><strong>Changes requested:</strong> {{ $correction }}</div>@endif
            @if ($buildingCorrection ?? null)
                <section class="civic-application__form" aria-labelledby="building-correction-title">
                    <h2 id="building-correction-title">Engineering requested a replacement</h2>
                    <p>{{ \App\Domain\BusinessPermits\BuildingPermits::DOCUMENTS[$buildingCorrection->kind] }} · {{ $buildingCorrection->reason }}</p>
                    <p>Payment is unavailable until Engineering reviews the replacement.</p>
                    <form method="POST" enctype="multipart/form-data" action="{{ route('building-permits.documents.replace', $application) }}">
                        @csrf
                        <input type="hidden" name="correction" value="{{ $buildingCorrection->id }}">
                        <label for="building-replacement">Replacement PDF (up to 2 MB)</label>
                        <input id="building-replacement" type="file" name="replacement" accept=".pdf,application/pdf" required>
                        <button type="submit" class="civic-button">Submit replacement to Engineering</button>
                    </form>
                </section>
            @endif
            @if (($officeAssignment ?? null) && empty($buildingCorrection))
                <p role="status">{{ $officeAssignment->kind === 'hold' ? 'Waiting for an authorized office assignment.' : 'Waiting for '.$officeTask->office_name.' to complete '.($building ? 'plan and site review.' : 'the site visit.') }} Payment is unavailable until this step is complete.</p>
            @endif
            @if ($receiptAvailable ?? false)
                <p><a class="civic-button" href="{{ route('business-permits.receipt', $application) }}">Download official receipt</a></p>
            @endif
            @if (($permit ?? null)?->released_at)<div class="civic-application__success" role="status">Permit {{ $permit->permit_number }} was recorded as released to {{ $permit->released_to }}. <a download href="{{ route('business-permits.document', $application) }}">Download permit PDF</a>. The PDF does not contain a digital signature; contact the issuing office for the signed permit.</div>@elseif ($permitPending ?? null)<p role="status">{{ $permitPending }}</p>@endif
            @if ($canRenew ?? false)
                <form method="POST" action="{{ route('business-permits.renew', $application) }}">
                    @csrf
                    <button type="submit" class="civic-button">Renew this permit</button>
                </form>
            @endif
            @if ($renewalAssessment ?? null)
                <section class="civic-application__success" aria-label="Approved renewal assessment">
                    <h2>Approved renewal assessment</h2>
                    <dl>
                        @foreach ($renewalAssessment['lines'] as $line)
                            <dt>{{ $line['description'] }}</dt>
                            <dd>₱{{ number_format($line['amount'], 2) }}</dd>
                        @endforeach
                    </dl>
                    <p><strong>Approved total ₱{{ number_format($renewalAssessment['total'], 2) }}</strong></p>
                    @unless ($paymentId ?? null)
                        <p>Online renewal payment is unavailable.</p>
                    @endunless
                </section>
            @endif
            <div class="civic-application__grid">
                <form method="POST" action="{{ $application->exists ? route('business-permits.update', $application) : route('business-permits.store') }}" class="civic-application__form">
                    @csrf
                    @if ($application->exists) @method('PUT') @else <input type="hidden" name="fee" value="{{ $product->sku }}"> @endif
                    @if ($intakeQuestions ?? [])
                        <h2>Saved application answers</h2>
                        <dl>
                            @foreach ($intakeQuestions as $key => $question)
                                @php $answer = $application->question_answers[$key] ?? null; @endphp
                                <dt>{{ $question['label'] }}</dt>
                                <dd>{{ $answer === null ? 'Unanswered' : ($question['type'] === 'boolean' ? ucfirst($answer) : $answer) }} @if ($answer !== null && $question['units']){{ $question['units'] }}@endif</dd>
                            @endforeach
                        </dl>
                    @endif
                    @if ($application->classification_selection)
                        <h2>Selected activities</h2>
                        <p>{{ implode(', ', $application->classification_selection) }}</p>
                    @endif
                    <h2>{{ $building ? 'Project details' : 'Business details' }}</h2><p>All fields are required before submission.</p>
                    <fieldset @disabled($application->exists && ! $application->isEditable())>
                    @foreach (['business_name' => $building ? 'Project name' : 'Business name', 'owner_name' => $building ? 'Applicant or representative' : 'Business owner or authorized representative', 'business_address' => $building ? 'Project site address' : 'Business address', 'nature_of_business' => $building ? 'Proposed work' : 'Nature of business', 'contact_number' => 'Contact number'] as $field => $label)
                        <label for="{{ $field }}">{{ $label }}</label>
                        <input id="{{ $field }}" name="{{ $field }}" value="{{ old($field, $application->$field) }}" maxlength="255" @error($field) aria-invalid="true" aria-describedby="{{ $field }}-error" @enderror>
                        @error($field)<span class="civic-application__field-error" id="{{ $field }}-error">{{ $message }}</span>@enderror
                    @endforeach
                    @if ($application->isRenewal())
                        @php $receipts = $application->renewal_receipts_minor; @endphp
                        <h2>Gross receipts</h2>
                        <label for="renewal_receipts_year">Receipts year</label>
                        <input id="renewal_receipts_year" name="renewal_receipts_year" inputmode="numeric" maxlength="4" value="{{ old('renewal_receipts_year', $application->renewal_receipts_year) }}">
                        @if (count($application->classification_selection ?? []) > 1)
                            @foreach ($application->classification_selection as $sku => $label)
                                @php $minor = $application->renewal_activity_receipts[$sku] ?? null; @endphp
                                <label for="renewal-receipts-{{ $sku }}">Declared gross receipts for {{ $label }} (₱)</label>
                                <input id="renewal-receipts-{{ $sku }}" name="renewal_activity_receipts[{{ $sku }}]" inputmode="decimal" maxlength="13" value="{{ old('renewal_activity_receipts.'.$sku, $minor === null ? null : sprintf('%d.%02d', intdiv($minor, 100), $minor % 100)) }}">
                            @endforeach
                        @else
                            <label for="renewal_receipts">Declared gross receipts (₱)</label>
                            <input id="renewal_receipts" name="renewal_receipts" inputmode="decimal" maxlength="13" value="{{ old('renewal_receipts', $receipts === null ? null : sprintf('%d.%02d', intdiv($receipts, 100), $receipts % 100)) }}">
                        @endif
                    @endif
                    </fieldset>
                    @if (! $application->exists || $application->isEditable())
                    <button class="civic-button" type="submit">Save draft <span>→</span></button>
                    @endif
                </form>
                <aside class="civic-fee-card"><span class="civic-label">{{ $building ? 'MUNICIPAL SERVICE' : 'SELECTED FEE CLASSIFICATION' }}</span><div class="civic-fee-card__info"><strong>{{ $application->fee_name ?? $product->name }}</strong></div><p class="civic-fee-card__note">{{ $building ? 'Engineering reviews the application before the fee is assessed.' : 'This selection is a starting point, not an assessment. The issuing office will confirm the classification and fees.' }}</p>@if ($classification = $rulePin['correction'] ?? null)
                        <div class="civic-fee-card__info">
                            <span>YOUR ORIGINAL CLASSIFICATION</span><strong>{{ $application->fee_name }} ({{ $rulePin['declared_sku'] }})</strong>
                            <span>MUNICIPAL CHARGE CLASSIFICATION</span><strong>{{ $classification->corrected_name }} ({{ $classification->corrected_sku }})</strong>
                        </div>
                        <p class="civic-fee-card__note">{{ $classification->reason }}</p>
                        @unless ($paymentId ?? null)<p class="civic-fee-card__note">Payment is available after the revised assessment is approved.</p>@endunless
                    @endif
                    @if (! empty($rulePin['business_labels']))
                        <p class="civic-fee-card__note">Lines of business · {{ implode(', ', $rulePin['business_labels']) }}</p>
                    @endif
                    <div class="civic-fee-card__rule"></div><div class="civic-fee-card__info"><span>APPLICATION STATUS</span><strong>{{ $application->exists ? $application->status->label() : 'Draft · Not submitted' }}</strong></div>@if ($application->exists && $application->isEditable())<p class="civic-fee-card__note">Save your latest changes before submitting for review.</p><form method="{{ $requiresSignature ? 'GET' : 'POST' }}" action="{{ route($requiresSignature ? 'business-permits.review' : 'business-permits.submit', $application) }}">@unless($requiresSignature) @csrf @endunless
                    @if ($application->status === \App\Domain\BusinessPermits\ApplicationStatus::Draft && ! $application->classification_selection)
                        @php
                            $businessOptions = array_diff_key(app(\App\Domain\BusinessPermits\FixedBusinessFees::class)->options($application->fee_sku), [$application->fee_sku => true]);
                        @endphp
                        @if ($businessOptions)
                            <label>Second line of business (optional)
                                <select name="second_business">
                                    <option value="">Apply for this business only</option>
                                    @foreach ($businessOptions as $sku => $name)
                                        <option value="{{ $sku }}" @selected(old('second_business') === $sku)>{{ $name }}</option>
                                    @endforeach
                                </select>
                            </label>
                        @endif
                    @endif
                    @if (($asksAboutAlterations ?? false) && ! isset($application->question_answers['premises_altered']))
                        <fieldset>
                            <legend>Have the premises been altered?</legend>
                            <label><input type="radio" name="premises_altered" value="yes" required @checked(old('premises_altered') === 'yes')> Yes</label>
                            <label><input type="radio" name="premises_altered" value="no" @checked(old('premises_altered') === 'no')> No</label>
                        </fieldset>
                    @endif
                    <button class="civic-button" type="submit">{{ $requiresSignature ? 'Review and sign' : 'Submit for review' }} <span>→</span></button></form>@endif<p class="civic-fee-card__note">Review does not approve a permit or establish an amount due.</p>@if ($paymentId ?? null)<a class="civic-button" href="{{ route('business-permits.payment.show', $paymentId) }}">Review assessment and payment →</a>@endif</aside>
            </div>
        </div></div>
    </div>
</x-shop::layouts>
