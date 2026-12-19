@if (\App\Domain\BusinessPermits\PermitWalkthroughAccess::allows(request(), (bool) app(\App\Domain\BusinessPermits\PilotActivation::class)->current())
    && is_file(public_path('workflow-editor/manifest.json')) && ! \Illuminate\Support\Facades\Vite::isRunningHot())
    @php
        $steps = [
            ['admin.permit-commissioning.guide', 'commissioning', 'Guided Commissioning', 'Review the setup order and the published revisions selected for new applications.'],
            ['admin.catalog.products.index', 'catalogue', 'Catalogue', 'Review the products available in Bagisto. The filters and table scroll work as usual during the tour.'],
            ['admin.permit-commissioning.fees.edit', 'fees', 'Fee rules', 'See where staff review fee schedules, preview estimates, and select revisions for new applications.'],
        ];
        $index = array_search(request()->route()->getName(), array_column($steps, 0), true);
        $step = $steps[$index];
        $tourUrl = fn (int $index) => route($steps[$index][0], ['permit_tour' => 1]);
    @endphp
    <aside class="permit-native-tour" aria-label="Walkthrough Companion" data-target="{{ $step[1] }}" hidden>
        <button class="permit-native-tour__handle" aria-label="Move Walkthrough Companion with arrow keys" type="button">Walkthrough Companion · Move panel</button>
        <p>Read-only tour · {{ $index + 1 }} of {{ count($steps) }}</p>
        <h2>{{ $step[2] }}</h2>
        <details>
            <summary>Step tutorial</summary>
            <p>{{ $step[3] }}</p>
        </details>
        <nav aria-label="Tour controls">
            @if ($index > 0)
                <a href="{{ $tourUrl($index - 1) }}">Back</a>
                <a href="{{ $tourUrl(0) }}">Start over</a>
            @endif
            @if (isset($steps[$index + 1]))
                <a class="permit-native-tour__primary" href="{{ $tourUrl($index + 1) }}">Next</a>
            @else
                <a class="permit-native-tour__primary" href="{{ route($step[0]) }}">Finish</a>
            @endif
            <a href="{{ route($step[0]) }}">Exit tour</a>
        </nav>
    </aside>
    @vite('resources/js/permit-native-tour.js', 'workflow-editor')
@endif
