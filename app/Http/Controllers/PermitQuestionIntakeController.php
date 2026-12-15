<?php

namespace App\Http\Controllers;

use App\Domain\BusinessPermits\PermitQuestionIntake;
use App\Domain\BusinessPermits\PermitQuestionRevisions;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class PermitQuestionIntakeController extends Controller
{
    public function __invoke(Request $request, PermitQuestionIntake $intake, PermitQuestionRevisions $revisions): RedirectResponse
    {
        $data = $request->validate(['sku' => 'required|string|max:100', 'revision' => 'required|integer|min:1', 'answers' => 'sometimes|array|max:500']);
        $pending = $intake->capture($data['sku'], (int) $data['revision'], $data['answers'] ?? [], $revisions);
        $request->session()->put(PermitQuestionIntake::SESSION_KEY, $pending + [
            'id' => (string) Str::uuid(), 'expires' => now()->addHour()->timestamp, 'channel' => core()->getCurrentChannel()->code,
        ]);

        if (! auth('customer')->check()) {
            $request->session()->put('shop.url.intended', route('business-permits.index'));

            return redirect()->route('shop.customer.session.index');
        }

        return redirect()->route('business-permits.index');
    }
}
