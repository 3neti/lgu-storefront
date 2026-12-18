<section id="renewal-readiness" class="permit-admin__card permit-admin__stack" aria-labelledby="renewal-readiness-title">
    <div class="permit-admin__card-head">
        <h2 id="renewal-readiness-title">Renewal readiness</h2>
        <span class="permit-admin__pill">Development</span>
    </div>
    <p>Review the configuration for new renewal submissions. Check the activities listed together on a prior permit to confirm the selected rules cover them.</p>
    <dl class="permit-admin__stack">
        <div>
            <dt class="font-semibold">Selected renewal fee revision</dt>
            <dd>{{ $renewal['revision'] ? 'Revision #'.$renewal['revision']->id : 'No usable revision selected' }}</dd>
        </div>
        <div>
            <dt class="font-semibold">Staff workflow</dt>
            <dd>{{ $renewal['definition'] ? $renewal['definition']->workflow.' v'.$renewal['definition']->version.' (#'.$renewal['definition']->id.')' : 'No published staff workflow linked' }}</dd>
        </div>
        <div>
            <dt class="font-semibold">Permit template</dt>
            <dd>{{ $permitTemplate ? $permitTemplate->name.' · Version #'.$permitTemplate->id : 'Built-in municipal layout' }}</dd>
        </div>
    </dl>

    @if ($renewal['configurationError'])
        <p>{{ $renewal['configurationError'] }}</p>
    @else
        <p>{{ count($renewal['schedules']) }} individual schedules · {{ count($renewal['groups']) }} configured activity groups</p>
        <form method="GET" action="{{ route('admin.permit-commissioning.guide') }}#renewal-readiness" class="permit-admin__stack">
            <details class="permit-admin__disclosure" @if ($renewal['activities']) open @endif>
                <summary>Choose activities to check</summary>
                <fieldset class="permit-admin__stack">
                    <legend class="sr-only">Activities on the prior permit</legend>
                    @foreach ($renewal['options'] as $sku => $name)
                        <label><input type="checkbox" name="renewal_activities[]" value="{{ $sku }}" @checked(in_array($sku, $renewal['activities'], true))> {{ $name }}</label>
                    @endforeach
                </fieldset>
            </details>
            <div><button class="secondary-button" type="submit">Check renewal coverage</button></div>
        </form>
        @if ($renewal['activities'])
            <div class="permit-admin__stack" role="status">
                <p><strong>{{ implode(' + ', array_map(fn ($sku) => $renewal['options'][$sku], $renewal['activities'])) }}</strong></p>
                @if ($renewal['missing'])
                    <p>Missing renewal schedule for {{ implode(', ', array_map(fn ($sku) => $renewal['options'][$sku], $renewal['missing'])) }}.</p>
                @elseif ($renewal['missingGroup'])
                    <p>Missing renewal activity group. Add <code>{{ implode('+', $renewal['activities']) }}</code> under <code>activity_groups</code>, then preview and publish the corrected rules.</p>
                @else
                    <p>The selected revision covers these renewal activities.</p>
                @endif
            </div>
        @endif
    @endif

    <div>
        @unless ($activePilot)
            <a class="permit-admin__master" href="{{ route('admin.permit-commissioning.renewal-fees.show') }}">Edit renewal fee rules</a>
            <a class="permit-admin__master" href="{{ route('admin.permit-commissioning.prior-permits.show') }}">Import prior permits</a>
        @endunless
        <a class="permit-admin__master" href="{{ route('admin.permit-commissioning.templates.index') }}">Manage permit templates</a>
    </div>
</section>
