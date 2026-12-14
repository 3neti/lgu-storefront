<x-admin::layouts>
    <x-slot:title>Commissioning rule preview</x-slot:title>

    <div class="permit-admin">
        @include('business-permits.admin-nav')

        <a class="permit-admin__back" href="{{ route('admin.permit-commissioning.show') }}">← Permit Workflow</a>
        <h1 class="permit-admin__title">Preview inherited rules</h1>
        <p>Sample commissioning rules for testing. Preview amounts do not affect checkout.</p>
        @if (session('status'))
            <p class="permit-admin__notice permit-admin__notice--success" role="status">{{ session('status') }}</p>
        @endif
        @foreach ($errors->all() as $error)
            <p role="alert" class="permit-admin__notice permit-admin__notice--error">{{ $error }}</p>
        @endforeach
        <form class="permit-admin__card permit-admin__fields">
            <label class="grid gap-1">Catalogue SKU
                <select name="sku" required class="rounded border p-2 dark:bg-gray-900">
                    @foreach ($skus as $sku)
                        <option value="{{ $sku }}" @selected($sku === ($result['sku'] ?? null))>{{ $sku }}</option>
                    @endforeach
                </select>
            </label>
            <label class="grid gap-1">Have the premises been altered?
                <select name="altered" class="rounded border p-2 dark:bg-gray-900">
                    <option value="">Unanswered</option>
                    <option value="yes" @selected($answer === 'yes')>Yes</option>
                    <option value="no" @selected($answer === 'no')>No</option>
                </select>
            </label>
            <div>
                <button class="primary-button">Preview rules</button>
                @if (bouncer()->hasPermission('catalog.products'))
                    <a class="permit-admin__master" href="{{ route('admin.catalog.products.index') }}">View catalogue products</a>
                @endif
            </div>
        </form>
        @if ($result)
            <section class="rounded border p-4">
                <h2 class="font-semibold">{{ $result['sku'] }} · {{ $result['category'] }}</h2>
                <h3 class="mt-3 font-medium">Fee outcomes</h3>
                <ul class="list-disc pl-5">
                    @foreach ($result['fees'] as $office => $fee)
                        <li>{{ ucfirst($office) }} · {{ match ($fee['outcome']) {
                            'fixed' => '₱'.number_format($fee['minor'] / 100, 2),
                            'no_charge' => 'No charge',
                            'manual' => 'Manual determination',
                            default => 'Invalid outcome',
                        } }} · {{ $fee['source'] }}</li>
                    @endforeach
                </ul>
                <h3 class="mt-3 font-medium">Required office work</h3>
                @forelse ($result['tasks'] as $task)
                    <p>{{ ucfirst($task['office']) }} · {{ $task['action'] }} · {{ $task['source'] }}</p>
                @empty
                    <p>No office work triggered by these answers.</p>
                @endforelse
                @if ($result['errors'])
                    <h3 class="mt-3 font-medium">Readiness</h3>
                    @foreach ($result['errors'] as $error)
                        <p>{{ $error }}</p>
                    @endforeach
                @endif
            </section>
        @endif
        @if (session('status'))
            <p role="status" class="permit-admin__notice permit-admin__notice--success">{{ session('status') }}</p>
        @endif
        <form method="POST" action="{{ route('admin.permit-commissioning.rules.review') }}" class="permit-admin__card permit-admin__stack">
            @csrf
            <h2 class="font-semibold" id="publish-rule-revision">Review a municipality rule document</h2>
            <label class="grid gap-1">Municipality key <input name="municipality" value="{{ old('municipality') }}" required maxlength="64" class="rounded border p-2 dark:bg-gray-900"></label>
            <label class="grid gap-1">Rule document (JSON)
                <textarea name="rules" required rows="15" maxlength="32000" class="rounded border p-2 font-mono dark:bg-gray-900">{{ old('rules', json_encode(config('permit-rule-preview'), JSON_PRETTY_PRINT)) }}</textarea>
            </label>
            <div><button class="primary-button">Review for publication</button></div>
        </form>
    </div>
</x-admin::layouts>
