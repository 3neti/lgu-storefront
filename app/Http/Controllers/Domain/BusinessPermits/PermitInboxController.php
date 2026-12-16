<?php

namespace App\Http\Controllers\Domain\BusinessPermits;

use App\Domain\BusinessPermits\PermitInbox;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class PermitInboxController
{
    public function index(PermitInbox $inbox): View
    {
        $messages = $inbox->messages(auth('customer')->id())
            ->orderByDesc('messages.available_at')->orderByDesc('messages.kind')->orderByDesc('messages.reference');

        return view('business-permits.inbox', [
            'unread' => (clone $messages)->whereNull('reads.read_at')->count(),
            'messages' => $messages->paginate(20),
        ]);
    }

    public function open(string $kind, int $reference, PermitInbox $inbox): RedirectResponse
    {
        $customer = auth('customer')->id();
        abort_unless($inbox->messages($customer)->where('messages.kind', $kind)
            ->where('messages.reference', $reference)->exists(), 404);

        DB::table('permit_inbox_reads')->insertOrIgnore([
            'customer_id' => $customer, 'kind' => $kind, 'reference' => $reference, 'read_at' => now(),
        ]);

        return redirect()->route(match ($kind) {
            'assessment' => 'business-permits.payment.show',
            'receipt' => 'business-permits.receipt',
            'permit' => 'business-permits.document',
        }, $reference);
    }
}
