@if (\App\Domain\BusinessPermits\PermitWalkthroughAccess::allows(request(), (bool) app(\App\Domain\BusinessPermits\PilotActivation::class)->current())
    && is_file(public_path('workflow-editor/manifest.json')) && ! \Illuminate\Support\Facades\Vite::isRunningHot())
    @php
        $steps = [
            ['admin.permit-commissioning.guide', 'Guided Commissioning', 'Review the setup order and the published revisions selected for new applications.'],
            ['admin.catalog.products.index', 'Catalogue', 'The catalogue opens with an example search. Edit it and press Enter to try another search.'],
            ['admin.permit-commissioning.fees.edit', 'Fee rules', 'Review where the municipality sets its fee rules. Next opens a sample estimate you can edit without publishing.'],
            ['admin.permit-commissioning.fees.edit', 'Sample estimate', 'Edit the sample answers, then calculate or reset the estimate. Finish closes the Companion.'],
        ];
        $route = request()->route()->getName();
        $onFees = request()->routeIs('admin.permit-commissioning.fees.edit', 'admin.permit-commissioning.fees.calculate');
        $index = $onFees
            ? (request()->query('tour_step') === 'estimate' || request()->routeIs('admin.permit-commissioning.fees.calculate') ? 3 : 2)
            : array_search($route, array_column($steps, 0), true);
        $step = $steps[$index];
        $tourUrl = fn (int $index) => route($steps[$index][0], [
            'permit_tour' => 1,
            ...($index === 1 ? ['search' => 'Micro industry'] : []),
            ...($index === 3 ? ['tour_step' => 'estimate'] : []),
        ]).($index === 3 ? '#fee-calculator' : '');
    @endphp
    <aside class="permit-native-tour" aria-label="Walkthrough Companion" hidden>
        <button class="permit-native-tour__handle" aria-label="Move Walkthrough Companion with arrow keys" type="button">Walkthrough Companion · Move panel</button>
        <p>Step {{ $index + 1 }} of {{ count($steps) }}</p>
        <h2 class="permit-native-tour__title">{{ $step[1] }}</h2>
        <nav class="permit-native-tour__actions" aria-label="Walkthrough controls">
            @if ($index > 0)
                <a class="permit-native-tour__secondary" href="{{ $tourUrl($index - 1) }}">Back</a>
            @else
                <span class="permit-native-tour__secondary" aria-disabled="true">Back</span>
            @endif
            @if (isset($steps[$index + 1]))
                <a class="permit-native-tour__next" href="{{ $tourUrl($index + 1) }}">Next</a>
            @else
                <a class="permit-native-tour__next" href="{{ route($step[0]) }}#fee-calculator">Finish</a>
            @endif
        </nav>
        <details>
            <summary>Jump to step</summary>
            <ol class="permit-native-tour__links">
                @foreach ($steps as $number => $item)
                    <li>
                        <a href="{{ $tourUrl($number) }}" @if ($number === $index) aria-current="page" @endif>{{ $item[1] }}</a>
                    </li>
                @endforeach
            </ol>
        </details>
        <details data-tour-tutorial>
            <summary>About this page</summary>
            <p>{{ $step[2] }}</p>
        </details>
        <div class="permit-native-tour__actions">
            <a class="permit-native-tour__close" href="{{ $tourUrl(0) }}">Start over</a>
            <a class="permit-native-tour__close" href="{{ route($step[0]) }}">Close Companion</a>
        </div>
    </aside>
    @vite('resources/js/permit-native-tour.js', 'workflow-editor')
@endif
