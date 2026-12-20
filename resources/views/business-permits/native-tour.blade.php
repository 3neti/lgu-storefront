@if (\App\Domain\BusinessPermits\PermitWalkthroughAccess::allows(request(), (bool) app(\App\Domain\BusinessPermits\PilotActivation::class)->current())
    && is_file(public_path('workflow-editor/manifest.json')) && ! \Illuminate\Support\Facades\Vite::isRunningHot())
    @php
        $steps = [
            ['admin.permit-commissioning.guide', 'Guided Commissioning', 'Review the setup order and the published revisions selected for new applications.'],
            ['admin.catalog.products.index', 'Catalogue', 'The catalogue opens with an example search. Edit it and press Enter to try another search.'],
            ['admin.permit-commissioning.fees.edit', 'Fee rules', 'Try the editable example in the sample estimate form. Calculate estimate previews the amount without publishing fee rules.'],
        ];
        $index = array_search(request()->route()->getName(), array_column($steps, 0), true);
        $step = $steps[$index];
        $tourUrl = fn (int $index) => route($steps[$index][0], [
            'permit_tour' => 1,
            ...($index === 1 ? ['search' => 'Micro industry'] : []),
        ]).($index === 2 ? '#fee-calculator' : '');
    @endphp
    <aside class="permit-native-tour" aria-label="Walkthrough Companion" hidden>
        <button class="permit-native-tour__handle" aria-label="Move Walkthrough Companion with arrow keys" type="button">Walkthrough Companion · Move panel</button>
        <nav aria-label="Walkthrough pages">
            <ol class="permit-native-tour__links">
                @foreach ($steps as $number => $item)
                    <li>
                        <a href="{{ $tourUrl($number) }}" @if ($number === $index) aria-current="page" @endif>{{ $item[1] }}</a>
                    </li>
                @endforeach
            </ol>
        </nav>
        <details>
            <summary>About this page</summary>
            <p>{{ $step[2] }}</p>
        </details>
        <div class="permit-native-tour__actions">
            @if (isset($steps[$index + 1]))
                <a class="permit-native-tour__next" href="{{ $tourUrl($index + 1) }}">Next</a>
                <a class="permit-native-tour__close" href="{{ route($step[0]) }}">Close Companion</a>
            @else
                <a class="permit-native-tour__next" href="{{ route($step[0]) }}#fee-calculator">Finish</a>
            @endif
        </div>
    </aside>
    @vite('resources/js/permit-native-tour.js', 'workflow-editor')
@endif
