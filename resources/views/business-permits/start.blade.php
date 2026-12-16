@push('styles')<link rel="stylesheet" href="{{ asset('themes/municipal-storefront.css') }}">@endpush
<x-shop::layouts :has-header="false" :has-feature="false" :has-footer="false">
    <x-slot:title>New Business Permit | Municipal services</x-slot:title>
    <div class="civic-site civic-detail">
        <div class="civic-container civic-application">
            <a class="civic-detail__back" href="{{ route('shop.home.index') }}">← Municipal services</a>
            <h1>New Business Permit</h1>
            <p class="civic-application__intro">Choose the business activities you plan to carry out at one premises.</p>
            @if ($errors->any())
                <div class="civic-application__error" role="alert">
                    @foreach ($errors->all() as $message)<p>{{ $message }}</p>@endforeach
                </div>
            @endif

            @if ($selection)
                <form method="post" action="{{ route('business-permits.start.store') }}" class="civic-application__form">
                    @csrf
                    <h2>Application questions</h2>
                    <p>{{ implode(', ', $selection) }}</p>
                    <a href="{{ route('business-permits.start') }}">Change activities</a>
                    <input type="hidden" name="revision" value="{{ $revision->id }}">
                    @foreach ($selection as $code => $name)
                        <input type="hidden" name="classifications[]" value="{{ $code }}">
                    @endforeach
                    @foreach ($questions as $key => $question)
                        <label for="permit-answer-{{ $key }}">
                            {{ $question['label'] }} @if ($question['units']) ({{ $question['units'] }}) @endif
                            <small>{{ $question['required'] ? 'Required' : 'Optional' }} · {{ $question['scope'] === 'application' ? 'Shared for this application' : 'For this activity' }}</small>
                        </label>
                        @if (in_array($question['type'], ['boolean', 'choice'], true))
                            <select id="permit-answer-{{ $key }}" name="answers[{{ $key }}]" @required($question['required'])>
                                <option value="">Select an answer</option>
                                @foreach ($question['type'] === 'boolean' ? ['yes', 'no'] : $question['choices'] as $choice)
                                    <option value="{{ $choice }}" @selected(old('answers.'.$key) === $choice)>{{ $question['type'] === 'boolean' ? ucfirst($choice) : $choice }}</option>
                                @endforeach
                            </select>
                        @else
                            <input id="permit-answer-{{ $key }}" name="answers[{{ $key }}]" type="number"
                                step="{{ $question['precision'] ? '0.'.str_repeat('0', $question['precision'] - 1).'1' : '1' }}"
                                @if ($question['minimum'] !== null) min="{{ $question['minimum'] }}" @endif
                                @if ($question['maximum'] !== null) max="{{ $question['maximum'] }}" @endif
                                value="{{ old('answers.'.$key) }}" @required($question['required'])>
                        @endif
                        @if ($question['help'])<p>{{ $question['help'] }}</p>@endif
                    @endforeach
                    <button class="civic-button" type="submit">Continue application</button>
                </form>
            @elseif ($available)
                <form method="get" action="{{ route('business-permits.start') }}" class="civic-application__form">
                    <fieldset>
                        <legend>Business activities</legend>
                        @if (count($available) > 1 && ! $canCombine)
                            <p>Choose one activity for this application.</p>
                        @endif
                        @foreach ($available as $code => $name)
                            <label><input type="{{ $canCombine ? 'checkbox' : 'radio' }}" name="classifications[]" value="{{ $code }}"> {{ $name }}</label>
                        @endforeach
                    </fieldset>
                    <button class="civic-button" type="submit">Continue to questions</button>
                </form>
                @if (! $canCombine && count($combinable) === 2)
                    <p><a href="{{ route('business-permits.start', ['classifications' => array_keys($combinable)]) }}">Apply for {{ implode(' and ', $combinable) }} together</a></p>
                @endif
            @else
                <p>Online applications are unavailable for these activities. Contact your business permits and licensing office.</p>
            @endif
        </div>
    </div>
</x-shop::layouts>
