<?php

namespace App\Http\Controllers\Domain\BusinessPermits;

use App\Domain\BusinessPermits\PermitStarterImport;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class PermitStarterImportController
{
    public function show(): View
    {
        return view('business-permits.starter-import');
    }

    public function preview(Request $request, PermitStarterImport $import): View
    {
        $data = $request->validate(['municipality' => ['required', 'regex:/\A[a-z][a-z0-9_-]{0,63}\z/']]);
        $plan = $import->preview($data['municipality']);
        $token = bin2hex(random_bytes(32));
        $request->session()->put('permit-starter-preview', [
            'token' => $token, 'municipality' => $data['municipality'], 'fingerprint' => $import->fingerprint($plan),
            'actor' => auth()->guard('admin')->id(), 'expires_at' => now()->addMinutes(15)->timestamp,
        ]);

        return view('business-permits.starter-import', compact('plan', 'token'));
    }

    public function import(Request $request, PermitStarterImport $import): RedirectResponse
    {
        $data = $request->validate(['token' => 'required|string|size:64']);
        $preview = $request->session()->pull('permit-starter-preview');
        if (! $preview || $preview['actor'] !== auth()->guard('admin')->id()
            || $preview['expires_at'] < now()->timestamp || ! hash_equals($preview['token'], $data['token'])) {
            return redirect()->route('admin.permit-starters.show')->withErrors(['starter_import' => 'Preview the import before confirming.']);
        }

        $import->import($preview['municipality'], $preview['fingerprint']);

        return redirect()->route('admin.permit-starters.show')->with('status', 'Starter records imported. Existing offices and roles were preserved.');
    }
}
