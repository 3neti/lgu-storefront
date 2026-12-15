<?php

namespace App\Http\Controllers\Domain\BusinessPermits;

use App\Domain\BusinessPermits\PermitQuestionRevisions;
use App\Domain\BusinessPermits\PermitQuestionWorkbook;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class PermitQuestionImportController
{
    private const ROUTE = 'admin.permit-commissioning.questions.';

    public function show(): View
    {
        return $this->page();
    }

    public function preview(Request $request, PermitQuestionWorkbook $workbook, PermitQuestionRevisions $revisions): View|RedirectResponse
    {
        $data = $request->validate([
            'workbook' => 'required|file|mimes:xlsx|max:2048',
            'intent' => 'nullable|in:preview,draft',
            'name' => 'required_if:intent,draft|nullable|string|max:120',
        ]);
        $sheets = $workbook->read($data['workbook']->getPathname());
        if (($data['intent'] ?? null) === 'draft') {
            $id = $revisions->save($data['name'], $sheets, auth('admin')->id());

            return redirect()->route(self::ROUTE.'review', $id)->with('status', 'Question draft saved. Review the effective questions before publishing.');
        }

        return $this->page(['results' => $revisions->resolve($sheets)]);
    }

    public function review(Request $request, int $revision, PermitQuestionRevisions $revisions): View
    {
        $record = DB::table('permit_question_revisions')->find($revision);
        abort_unless($record, 404);
        $results = $revisions->read($record);
        $request->session()->put('permit-question-review', [
            'id' => $revision, 'hash' => $record->fingerprint, 'actor' => auth('admin')->id(),
            'expires' => now()->addMinutes(30)->timestamp,
        ]);

        return $this->page(compact('record', 'results'));
    }

    public function publish(Request $request, int $revision, PermitQuestionRevisions $revisions): RedirectResponse
    {
        $request->validate(['reviewed' => 'accepted']);
        $review = $request->session()->pull('permit-question-review');
        if (! $review || $review['id'] !== $revision || $review['actor'] !== auth('admin')->id() || $review['expires'] < now()->timestamp) {
            throw ValidationException::withMessages(['revision' => 'Open the question revision and review it before publishing.']);
        }
        $revisions->publish($revision, $review['hash'], auth('admin')->id());

        return redirect()->route(self::ROUTE.'review', $revision)->with('status', 'Question revision published. Select it to display these questions on the storefront.');
    }

    public function select(int $revision, PermitQuestionRevisions $revisions): RedirectResponse
    {
        $revisions->select($revision);

        return redirect()->route(self::ROUTE.'review', $revision)->with('status', 'Question revision selected for the storefront.');
    }

    private function page(array $data = []): View
    {
        return view('business-permits.question-import', $data + [
            'revisions' => DB::table('permit_question_revisions')->latest('id')->paginate(15, ['id', 'name', 'published_at']),
            'active' => DB::table('permit_commissioning_settings')->where('id', 1)->value('question_revision_id'),
        ]);
    }
}
