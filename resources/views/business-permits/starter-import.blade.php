<x-admin::layouts>
    <x-slot:title>Commissioning starter import</x-slot:title>

    <div class="permit-admin">
        @include('business-permits.admin-nav')

        <a class="permit-admin__back" href="{{ route('admin.permit-commissioning.show') }}">← Permit Workflow</a>
        <h1 class="permit-admin__title">Import starter offices and roles</h1>

        @if (session('status')) <p role="status" class="permit-admin__notice permit-admin__notice--success">{{ session('status') }}</p> @endif
        @if ($errors->any())
            <ul role="alert" class="permit-admin__notice permit-admin__notice--error">
                @foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach
            </ul>
        @endif

        <form class="permit-admin__card permit-admin__stack" action="{{ route('admin.permit-starters.preview') }}" method="POST">
            @csrf
            <label for="municipality">Municipality key used by the published workflow</label>
            <input class="rounded border p-2 dark:bg-gray-900" name="municipality" id="municipality" value="{{ old('municipality', $plan['municipality'] ?? '') }}" required maxlength="64">
            <div><button class="primary-button">Preview starter import</button></div>
        </form>

        @isset($plan)
            <section class="permit-admin__card">
                <h2 class="font-semibold">Preview for {{ $plan['municipality'] }} · Template v{{ $plan['version'] }}</h2>
                <p>Existing records are skipped. Staff assignments are managed separately.</p>
                <h3 class="mt-4 font-medium">Offices</h3>
                <ul class="list-disc pl-5">
                    @foreach ($plan['offices'] as $code => $office)
                        <li>{{ ucfirst($office['action']) }} · {{ $office['name'] }} ({{ $code }})</li>
                    @endforeach
                </ul>
                <h3 class="mt-4 font-medium">Bagisto role templates</h3>
                <ul class="list-disc pl-5">
                    @foreach ($plan['roles'] as $role)
                        <li>{{ ucfirst($role['action']) }} · {{ $role['name'] }} @if($role['action'] !== 'skip')— {{ implode(', ', $role['permissions']) }}@endif</li>
                    @endforeach
                </ul>
                @if (in_array('blocked', array_column($plan['roles'], 'action'), true))
                    <p class="mt-4" role="alert">An administrator who can grant every listed permission must preview and import these roles.</p>
                @else
                    <form class="mt-4" method="POST" action="{{ route('admin.permit-starters.import') }}">
                        @csrf
                        <input type="hidden" name="token" value="{{ $token }}">
                        <button class="primary-button">Confirm starter import</button>
                    </form>
                @endif
            </section>
        @endisset
    </div>
</x-admin::layouts>
