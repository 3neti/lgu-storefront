@php($unread = app(\App\Domain\BusinessPermits\PermitInbox::class)->messages(auth('customer')->id())->whereNull('reads.read_at')->count())
<a class="inline-flex items-center gap-2 rounded-lg border px-4 py-2 text-sm font-medium" href="{{ route('business-permits.inbox') }}">
    Permit inbox
    @if ($unread)
        <span class="rounded-full bg-navyBlue px-2 py-1 text-xs text-white">{{ $unread }} unread</span>
    @endif
</a>
