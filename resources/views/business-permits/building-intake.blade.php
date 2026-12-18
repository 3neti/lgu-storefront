@push('styles')<link rel="stylesheet" href="{{ asset('themes/municipal-storefront.css') }}">@endpush
<x-shop::layouts :has-header="false" :has-feature="false" :has-footer="false">
    <x-slot:title>{{ $service::NAME }} | Municipal services</x-slot:title>
    <div class="civic-site civic-detail"><main class="civic-container civic-application">
        <a class="civic-detail__back" href="{{ route('business-permits.index') }}">← My applications</a>
        <h1>Apply for a {{ $service::NAME }}</h1>
        <p class="civic-application__intro">Development service. Engineering reviews the project and its supporting documents before assessment.</p>
        @if ($errors->any())
            <ul role="alert" class="civic-application__error">@foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul>
        @endif
        <form method="POST" enctype="multipart/form-data" action="{{ route('project-permits.submit', $service::SLUG) }}" class="civic-application__form">
            @csrf
            <input type="hidden" name="revision" value="{{ $revision->id }}">
            <h2>Project details</h2>
            @foreach (['business_name' => 'Project name', 'owner_name' => 'Applicant or authorized representative', 'business_address' => 'Project site address', 'nature_of_business' => 'Proposed work', 'contact_number' => 'Contact number'] as $field => $label)
                <label for="building-{{ $field }}">{{ $label }}</label>
                <input id="building-{{ $field }}" name="{{ $field }}" value="{{ old($field) }}" required maxlength="255">
            @endforeach
            <h2>Required documents</h2>
            <p>Upload each document as a PDF of up to 2 MB.</p>
            @foreach ($documents as $kind => $label)
                <label for="building-{{ $kind }}">{{ $label }}</label>
                <input id="building-{{ $kind }}" type="file" name="{{ $kind }}" accept=".pdf,application/pdf" required>
            @endforeach
            <label><input type="checkbox" name="confirmed" value="1" required> I confirm that the details and supporting documents are correct.</label>
            <button class="civic-button" type="submit">Submit {{ $service::NAME }} application</button>
        </form>
    </main></div>
</x-shop::layouts>
