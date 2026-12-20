<x-admin::layouts>
    <x-slot:title>Walkthrough Scripts</x-slot:title>

    <div class="permit-admin permit-admin__stack">
        @include('business-permits.admin-nav')

        <header>
            <a class="permit-admin__back" href="{{ route('admin.permit-commissioning.guide') }}">← Guided Commissioning</a>
            <h1 class="permit-admin__title mt-2">Walkthrough Scripts</h1>
            <p class="permit-admin__muted">Edit the rehearsal guidance, step order and panel settings. Launch the validated draft in a separate store with simulated QR Ph.</p>
        </header>

        @if ($errors->any())
            <div class="permit-admin__notice permit-admin__notice--error" role="alert">
                <ul>
                    @foreach ($errors->all() as $error)
                        <li>{{ $error }}</li>
                    @endforeach
                </ul>
            </div>
        @endif

        <section class="permit-admin__card permit-admin__stack" aria-labelledby="script-editor-heading">
            <h2 id="script-editor-heading" class="text-lg font-semibold">YAML editor</h2>
            <form method="GET" action="{{ route('admin.permit-commissioning.walkthrough-scripts.index') }}" class="flex flex-wrap items-end gap-3">
                <div class="flex flex-col gap-1">
                    <label for="script-profile">Walkthrough script</label>
                    <select id="script-profile" name="script" class="control">
                        @foreach ($profiles as $filename => $label)
                            <option value="{{ $filename }}" @selected($filename === $script)>{{ $label }}</option>
                        @endforeach
                    </select>
                </div>
                <button type="submit" class="secondary-button">Open script</button>
                @if ($saved)
                    <a class="secondary-button" href="{{ route('admin.permit-commissioning.walkthrough-scripts.index', ['script' => $script, 'bundled' => 1]) }}">View bundled YAML</a>
                @endif
            </form>

            <form method="POST" action="{{ route('admin.permit-commissioning.walkthrough-scripts.preview') }}" class="permit-admin__stack">
                @csrf
                <input type="hidden" name="script" value="{{ $script }}">
                <label class="flex flex-col gap-1">
                    Walkthrough YAML
                    <textarea name="walkthrough_yaml" rows="20" class="control w-full font-mono" spellcheck="false" maxlength="65536" required>{{ is_string(old('walkthrough_yaml')) ? old('walkthrough_yaml') : $yaml }}</textarea>
                </label>
                <p class="permit-admin__muted">The selected script supplies the sample fee, accounts and assets. Validated drafts are saved for this Admin session.</p>
                <div><button type="submit" class="primary-button">Validate and preview</button></div>
            </form>
        </section>

        @if ($steps)
            <section class="permit-admin__card permit-admin__stack" aria-labelledby="script-preview-heading">
                <h2 id="script-preview-heading" class="text-lg font-semibold">Step order and panel preview</h2>
                <p role="status">Validation passed · {{ count($steps) }} steps</p>
                <ol class="permit-admin__stack list-decimal pl-5">
                    @foreach ($steps as $step)
                        @php
                            $panel = $step['ui']['panel'];
                            $controls = $step['ui']['controls'];
                            $playback = $step['ui']['playback'];
                            [$edge, $side] = explode('-', $panel['placement']);
                            $offset = $panel['offset_px'];
                        @endphp
                        <li>
                            <details @if ($loop->first) open @endif>
                                <summary class="cursor-pointer">{{ $step['title'] }} · {{ $step['actor'] }}</summary>
                                <p class="permit-admin__muted mt-2">{{ $step['id'] }} · {{ $step['next']['action'] }} · {{ $panel['width_px'] }} px · {{ $panel['placement'] }}</p>
                                @if (isset($step['show_document']))
                                    <p class="permit-admin__muted">{{ ['payment_request' => 'Payment request with QR Ph', 'paid_invoice' => 'Paid Bagisto invoice', 'official_receipts' => 'Official receipts', 'issued_permit' => 'Issued business permit'][$step['show_document']] }}</p>
                                @endif
                                @if ($step['next']['action'] !== 'finished')
                                    <p class="permit-admin__muted">{{ $playback['pause_on_entry'] ? 'Playback pauses here' : 'Playback delay · '.$playback['delay_ms'].' ms' }}</p>
                                @endif
                                <div class="relative mt-2 min-h-56 overflow-auto rounded-lg border bg-slate-100 dark:bg-gray-800" aria-label="Panel layout preview">
                                    <div class="absolute max-h-48 overflow-auto rounded-lg bg-slate-900 p-3 text-white"
                                         style="{{ $edge }}: {{ $offset }}px; {{ $side }}: {{ $offset }}px; width: min({{ $panel['width_px'] }}px, calc(100% - {{ max(16, 2 * $offset) }}px));">
                                        <p class="font-semibold">{{ $step['title'] }}</p>
                                        <details class="my-2" @if ($controls['guidance_open']) open @endif>
                                            <summary>Step guidance</summary>
                                            <p>{{ $step['tutorial'] }}</p>
                                        </details>
                                        <p class="flex flex-wrap gap-2">
                                            <span class="rounded bg-white px-2 py-1 text-slate-900">{{ $step['next']['action'] === 'finished' ? $controls['finish'] : $controls['next'] }}</span>
                                            @if ($step['next']['action'] !== 'finished')<span class="rounded border px-2 py-1">{{ $controls['play'] }} / {{ $controls['pause'] }}</span>@endif
                                            @if ($controls['show_restart'])<span class="rounded border px-2 py-1">{{ $controls['restart'] }}</span>@endif
                                        </p>
                                    </div>
                                </div>
                            </details>
                        </li>
                    @endforeach
                </ol>
            </section>
        @endif

        @if ($saved)
            <section class="permit-admin__card permit-admin__stack">
                <h2 class="text-lg font-semibold">Launch the validated draft</h2>
                <form method="POST" target="_blank" rel="noopener noreferrer" action="{{ route('admin.permit-commissioning.walkthrough-scripts.launch') }}" class="permit-admin__stack">
                    @csrf
                    <input type="hidden" name="script" value="{{ $script }}">
                    <input type="hidden" name="draft_hash" value="{{ hash('sha256', $yaml) }}">
                    <label class="flex items-center gap-2">
                        <input type="checkbox" name="replace" value="1">
                        Replace a running rehearsal if it uses a different script
                    </label>
                    <div><button type="submit" class="primary-button">Launch validated draft</button></div>
                </form>
            </section>
        @endif
    </div>
</x-admin::layouts>
