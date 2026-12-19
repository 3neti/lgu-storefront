<?php

namespace App\Domain\BusinessPermits;

use Illuminate\Http\Request;

final class PermitWalkthroughAccess
{
    public static function allows(Request $request, bool $activePilot): bool
    {
        return PHP_OS_FAMILY === 'Darwin'
            && app()->environment('local')
            && config('permit-workflow.walkthrough_preview')
            && parse_url(config('app.url'), PHP_URL_HOST) === 'lgu.test'
            && $request->getHost() === 'lgu.test'
            && in_array($request->server('REMOTE_ADDR'), ['127.0.0.1', '::1'], true)
            && auth('admin')->user()?->role?->permission_type === 'all'
            && ! $activePilot
            && ! config('services.x_change_qr.enabled');
    }
}
