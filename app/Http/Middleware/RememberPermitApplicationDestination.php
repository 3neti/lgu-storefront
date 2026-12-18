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
            $destination = $request->routeIs('building-permits.start', 'excavation-permits.start', 'project-permits.start')
                ? $request->url()
                : route('business-permits.create', ['fee' => $request->query('fee')]);
            session()->put('shop.url.intended', $destination);
        }

        return $next($request);
    }
}
