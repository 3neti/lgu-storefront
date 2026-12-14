<?php

namespace App\Http\Controllers\Domain\BusinessPermits;

use App\Domain\BusinessPermits\CommissioningRulePreview;
use App\Domain\BusinessPermits\CommissioningRulePublication;
use App\Domain\BusinessPermits\PermitCommissioning;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class PermitCommissioningController
{
    public function show(PermitCommissioning $commissioning): View
    {
        $row = $commissioning->settings();
        $published = $row?->published ? json_decode($row->published, true, flags: JSON_THROW_ON_ERROR) : null;
        $draft = $row?->draft ? json_decode($row->draft, true, flags: JSON_THROW_ON_ERROR) : null;
        $readiness = $draft ? $commissioning->readiness($draft) : [];
        $skus = $commissioning->skus();
        $definitions = DB::table('permit_workflow_definitions')->whereNotNull('published_at')
            ->orderBy('municipality_key')->orderBy('workflow')->orderByDesc('version')->get(['id', 'municipality_key', 'workflow', 'version']);
        $modes = PermitCommissioning::MODES;

        return view('business-permits.commissioning', compact('row', 'published', 'draft', 'readiness', 'skus', 'definitions', 'modes'));
    }

    public function previewRules(Request $request, CommissioningRulePreview $preview): View
    {
        $draft = config('permit-rule-preview');
        $data = $request->validate(['sku' => ['nullable', Rule::in(array_keys($draft['skus']))], 'altered' => ['nullable', Rule::in(['yes', 'no'])]]);
        $answer = $data['altered'] ?? null;
        $result = filled($data['sku'] ?? null) ? $preview->resolve($draft, $data['sku'], filled($answer) ? $answer === 'yes' : null) : null;

        return view('business-permits.rule-preview', ['skus' => array_keys($draft['skus']), 'result' => $result, 'answer' => $answer]);
    }

    public function reviewRules(Request $request, CommissioningRulePublication $publication): View
    {
        $data = $request->validate([
            'municipality' => ['required', 'regex:/\A[a-z][a-z0-9_-]{0,63}\z/'],
            'rules' => 'required|string|max:32000',
        ]);
        $results = $publication->review($data['municipality'], $data['rules']);
        $token = bin2hex(random_bytes(32));
        $request->session()->put('permit-rule-review', $data + [
            'token' => $token, 'actor' => auth()->guard('admin')->id(), 'expires' => now()->addMinutes(15)->timestamp,
        ]);

        return view('business-permits.rule-review', compact('results', 'token', 'data'));
    }

    public function publishRules(Request $request, CommissioningRulePublication $publication): RedirectResponse
    {
        $data = $request->validate(['token' => 'required|string|size:64']);
        $review = $request->session()->pull('permit-rule-review');
        if (! $review || $review['actor'] !== auth()->guard('admin')->id() || $review['expires'] < now()->timestamp || ! hash_equals($review['token'], $data['token'])) {
            return redirect()->route('admin.permit-commissioning.rule-preview')->withErrors(['rules' => 'Review the current rule document first.']);
        }
        $id = $publication->publish($review['municipality'], $review['rules'], $review['actor']);

        return redirect()->route('admin.permit-commissioning.rule-preview')->with('status', "Published rule revision #{$id} for commissioning review.");
    }

    public function review(Request $request, PermitCommissioning $commissioning): RedirectResponse
    {
        $rules = [
            'default' => ['required', 'array:mode,definition_id'],
            'default.mode' => ['required', Rule::in(array_keys(PermitCommissioning::MODES))],
            'default.definition_id' => ['nullable', 'integer', 'min:1'],
            'overrides' => ['nullable', 'array', 'max:250'],
            'overrides.*' => ['array:mode,definition_id'],
            'overrides.*.mode' => ['nullable', Rule::in(array_keys(PermitCommissioning::MODES))],
            'overrides.*.definition_id' => ['nullable', 'integer', 'min:1'],
        ];
        $data = $request->validate($rules);
        $normalize = fn ($selection) => ['mode' => $selection['mode'], 'definition_id' => (int) ($selection['definition_id'] ?? 0)];
        $draft = ['default' => $normalize($data['default']), 'overrides' => []];

        foreach ($data['overrides'] ?? [] as $sku => $selection) {
            if (filled($selection['mode'] ?? null)) {
                $draft['overrides'][$sku] = $normalize($selection);
            }
        }

        $commissioning->review($draft, auth()->guard('admin')->id());

        return redirect()->route('admin.permit-commissioning.show');
    }

    public function publish(Request $request, PermitCommissioning $commissioning): RedirectResponse
    {
        $data = $request->validate(['review_token' => ['required', 'string', 'size:64']]);
        $commissioning->publish($data['review_token'], auth()->guard('admin')->id());

        return redirect()->route('admin.permit-commissioning.show')->with('status', 'Permit workflow settings published for new applications.');
    }
}
