<?php

namespace App\Http\Controllers;

use App\Domain\BusinessPermits\FixedBusinessFees;
use App\Domain\BusinessPermits\PermitClassifications;
use App\Domain\BusinessPermits\PermitQuestionIntake;
use App\Domain\BusinessPermits\PermitQuestionRevisions;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class NewBusinessPermitController extends Controller
{
    public function show(Request $request, PermitClassifications $register, PermitQuestionRevisions $revisions): View|RedirectResponse
    {
        $names = $register->names(activeOnly: true);
        $revision = $revisions->selected();
        $definitions = $revision ? $revisions->read($revision) : [];
        $available = array_intersect_key($names, $definitions);

        try {
            $selection = $this->selection($request, $names);
            if ($selection) {
                $this->ensureAvailable($selection, $definitions);
            }
            $questions = $register->questions($definitions, $selection);
        } catch (ValidationException $exception) {
            return redirect()->route('business-permits.start')->withErrors($exception->errors());
        }

        $combinable = array_intersect_key($available, array_flip(app(FixedBusinessFees::class)->eligibleClassifications()));
        $canCombine = count($combinable) > 1 && count($available) === count($combinable);

        return view('business-permits.start', compact('available', 'selection', 'questions', 'revision', 'canCombine', 'combinable'));
    }

    public function store(Request $request, PermitClassifications $register, PermitQuestionRevisions $revisions, PermitQuestionIntake $intake): RedirectResponse
    {
        $selection = $this->selection($request, $register->names(activeOnly: true));
        $data = $request->validate(['revision' => 'required|integer', 'answers' => 'sometimes|array|max:500']);
        $revision = $revisions->selected();
        if (! $selection || ! $revision || (int) $revision->id !== (int) $data['revision']) {
            throw ValidationException::withMessages(['classifications' => 'Choose your activities again to use the current application questions.']);
        }
        $definitions = $revisions->read($revision);
        $this->ensureAvailable($selection, $definitions);

        $request->session()->put(PermitQuestionIntake::SESSION_KEY, [
            'id' => (string) Str::uuid(), 'expires' => now()->addHour()->timestamp,
            'channel' => core()->getCurrentChannel()->code, 'sku' => array_key_first($selection),
            'revision' => (int) $revision->id, 'classification_selection' => $selection,
            'answers' => $intake->validateAnswers($register->questions($definitions, $selection), $data['answers'] ?? []),
        ]);

        if (auth('customer')->check()) {
            return redirect()->route('business-permits.index');
        }

        $request->session()->put('shop.url.intended', route('business-permits.index'));

        return redirect()->route('shop.customer.session.index');
    }

    private function selection(Request $request, array $names): array
    {
        $input = $request->validate([
            'classifications' => 'sometimes|required|array|min:1|max:2',
            'classifications.*' => ['required', 'string', 'distinct', Rule::in(array_keys($names))],
        ]);

        return array_intersect_key($names, array_flip($input['classifications'] ?? []));
    }

    private function canCombine(array $selection): bool
    {
        return array_diff_key($selection, app(FixedBusinessFees::class)->options(array_key_first($selection))) === [];
    }

    private function ensureAvailable(array $selection, array $definitions): void
    {
        if (array_diff_key($selection, $definitions) || (count($selection) > 1 && ! $this->canCombine($selection))) {
            throw ValidationException::withMessages(['classifications' => 'This activity combination is unavailable online. Choose one activity or contact the permitting office.']);
        }
    }
}
