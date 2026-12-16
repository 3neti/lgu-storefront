@php($alerts = app(\App\Domain\BusinessPermits\PermitStaffQueueAlerts::class)->forStaff(auth('admin')->id()))
@if ($alerts)
    <section aria-label="Permit work notifications" class="rounded-lg border border-gray-200 bg-white p-4 dark:border-gray-800 dark:bg-gray-900">
        <h2 class="text-base font-semibold text-gray-800 dark:text-white">Permit work notifications</h2>
        <ul class="mt-2 space-y-2">
            @foreach ($alerts as $alert)
                <li><a class="text-blue-700 underline dark:text-blue-400" href="{{ route($alert['route']) }}">{{ $alert['label'] }} ({{ $alert['count'] }})</a></li>
            @endforeach
        </ul>
    </section>
@endif
