<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class RememberPermitApplicationDestination
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! auth()->guard('customer')->check()) {
            session()->put('shop.url.intended', route('business-permits.create', ['fee' => $request->query('fee')]));
        }

        return $next($request);
    }
}
