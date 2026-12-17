<?php

namespace App\Http\Controllers\Domain\BusinessPermits;

use App\Domain\BusinessPermits\FixedBusinessFees;
use App\Domain\BusinessPermits\PermitCommissioning;
use App\Domain\BusinessPermits\PermitFeePreviewDraft;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

final class FixedBusinessFeePublicationController
{
    public function review(Request $request, int $draft, FixedBusinessFees $fees, PermitCommissioning $commissioning): View
    {
        $record = $this->draft($draft);
        $document = $record->document();
        $request->session()->forget('fixed-business-fee-review');
        $blockers = $scenarios = [];
        $token = $questionRevision = null;
        try {
            $scenarios = $fees->review($document);
            $questionRevision = array_column($scenarios, 'question_revision_id')[0] ?? null;
            $token = bin2hex(random_bytes(32));
            $request->session()->put('fixed-business-fee-review', [
                'draft' => $record->id, 'fingerprint' => $record->fingerprint, 'municipality' => $record->municipality_key, 'token' => $token,
                'actor' => auth()->guard('admin')->id(), 'expires' => now()->addMinutes(15)->timestamp, 'question_revision' => $questionRevision,
            ]);
        } catch (ValidationException $exception) {
            $blockers = $exception->validator->errors()->all();
        }

        return view('business-permits.fixed-fee-review', compact('record', 'document', 'scenarios', 'token', 'blockers', 'questionRevision') + [
            'classificationNames' => $commissioning->classificationNames(),
        ]);
    }

    public function publish(Request $request, int $draft, FixedBusinessFees $fees): RedirectResponse
    {
        $input = $request->validate(['token' => 'required|string|size:64']);
        $record = $this->draft($draft);
        $review = $request->session()->pull('fixed-business-fee-review');
        if (! $review || $review['draft'] !== $record->id || $review['fingerprint'] !== $record->fingerprint
            || $review['municipality'] !== $record->municipality_key || $review['actor'] !== auth()->guard('admin')->id()
            || $review['expires'] <= now()->timestamp || ! hash_equals($review['token'], $input['token'])) {
            throw ValidationException::withMessages(['fixed_fees' => 'Review the saved draft before publishing it.']);
        }
        $id = $fees->publish($record->municipality_key, $record->document(), $review['actor'], $review['question_revision'] ?? null);

        return redirect(route('admin.permit-commissioning.fees.edit').'#saved-fee-preview')
            ->with('status', "Published fixed-fee revision #{$id}. Select it separately to use it for new applications.");
    }

    public function select(Request $request, FixedBusinessFees $fees): RedirectResponse
    {
        $input = $request->validate(['revision' => 'required|integer']);
        $revision = $fees->published()->whereIn('municipality_key', $this->activeMunicipalities())->find($input['revision']);
        if (! $revision) {
            throw ValidationException::withMessages(['revision' => 'Choose a published fixed-fee revision for an active LGU setup.']);
        }
        $fees->selectRevision((int) $revision->id);

        return redirect(route('admin.permit-commissioning.fees.edit').'#saved-fee-preview')
            ->with('status', "Fixed-fee revision #{$revision->id} selected for new staff-reviewed applications.");
    }

    private function draft(int $id): PermitFeePreviewDraft
    {
        return PermitFeePreviewDraft::whereIn('municipality_key', $this->activeMunicipalities())->findOrFail($id);
    }

    private function activeMunicipalities(): array
    {
        return DB::table('permit_offices')->where('active', true)->distinct()->pluck('municipality_key')->all();
    }
}
