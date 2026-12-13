<?php

namespace App\Http\Controllers\Domain\BusinessPermits;

use App\Domain\BusinessPermits\PublicPermitVerification;
use App\Http\Controllers\Controller;
use Illuminate\Http\Response;

class PublicPermitVerificationController extends Controller
{
    public function __invoke(string $reference, PublicPermitVerification $verification): Response
    {
        $permit = $verification->find($reference);
        abort_unless($permit, 404);

        return response()->view('business-permits.public-verification', compact('permit'))->header('Cache-Control', 'no-store, private')->header('X-Robots-Tag', 'noindex, nofollow');
    }
}
