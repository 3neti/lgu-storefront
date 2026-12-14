<?php

namespace App\Http\Controllers\Domain\BusinessPermits;

use App\Domain\BusinessPermits\CommissioningRulePreview;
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
