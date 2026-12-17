<?php

namespace App\Http\Controllers\Domain\BusinessPermits;

use App\Domain\BusinessPermits\PermitRenewals;
use App\Domain\BusinessPermits\PilotActivation;
use App\Domain\BusinessPermits\RenewalFeePublication;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Symfony\Component\Yaml\Yaml;

final class RenewalFeeController
{
    public function __construct(private RenewalFeePublication $fees) {}

    public function show(): View
    {
        $this->requireDevelopment();
        $selected = app(PermitRenewals::class)->selectedRevisionId();
        $revision = $selected ? DB::table('permit_rule_revisions')->find($selected) : null;
        $rules = $revision ? json_decode($revision->rules, true, flags: JSON_THROW_ON_ERROR) : [];
        $yaml = Yaml::dump(array_intersect_key($rules, ['skus' => true, 'activity_groups' => true]) ?: $this->fees->example(), 8, 2);

        return $this->editor($yaml, $selected, $rules['definition_id'] ?? null, "MAYOR-FRESH-FISH-RETAILER: 1300000.00\nMAYOR-EGG-DEALER: 2100000.00");
    }

    public function preview(Request $request): View
    {
        $this->requireDevelopment();
        $request->session()->forget('renewal-fee-review');
        $input = $request->validate([
            'workflow' => 'required|integer|min:1', 'rules' => 'required|string|max:60000', 'samples' => 'required|string|max:4000',
        ]);
        $workflow = (int) $input['workflow'];
        if (! $this->fees->workflows()->find($workflow)) {
            throw ValidationException::withMessages(['workflow' => 'Choose a published staff workflow.']);
        }
        $receipts = [];
        foreach (preg_split('/\R/', trim($input['samples'])) as $line) {
            if (! preg_match('/\A(MAYOR-[A-Z0-9-]+):[ \t]*([0-9]{1,10})(?:\.([0-9]{1,2}))?\z/', trim($line), $parts)
                || isset($receipts[$parts[1]])) {
                throw ValidationException::withMessages(['samples' => 'Enter one unique SKU and peso amount per line.']);
            }
            $receipts[$parts[1]] = (int) $parts[2] * 100 + (int) str_pad($parts[3] ?? '', 2, '0');
        }

        $review = $this->fees->review($input['rules'], $receipts);
        $token = bin2hex(random_bytes(32));
        $request->session()->put('renewal-fee-review', [
            'actor' => (int) auth('admin')->id(), 'token' => $token, 'expires' => now()->addMinutes(15)->timestamp,
            'rules' => $review['rules'], 'workflow' => $workflow,
        ]);

        return $this->editor($input['rules'], app(PermitRenewals::class)->selectedRevisionId(), $workflow, $input['samples'], $review, $token);
    }

    public function publish(Request $request): RedirectResponse
    {
        $this->requireDevelopment();
        $input = $request->validate(['token' => 'required|string|size:64']);
        $review = $request->session()->pull('renewal-fee-review');
        if (! $review || $review['actor'] !== (int) auth('admin')->id() || $review['expires'] <= now()->timestamp
            || ! hash_equals($review['token'], $input['token'])) {
            throw ValidationException::withMessages(['rules' => 'Preview the renewal rules again before publishing.']);
        }
        $id = $this->fees->publish($review['workflow'], $review['rules'], $review['actor'], select: true);

        return redirect()->route('admin.permit-commissioning.renewal-fees.show')
            ->with('status', "Published renewal revision #{$id} for new submissions.");
    }

    private function requireDevelopment(): void
    {
        abort_unless(app()->environment('local', 'testing'), 404);
        abort_if(app(PilotActivation::class)->current(), 409, 'Pause the live pilot before editing development renewal rules.');
    }

    private function editor(string $yaml, ?int $selected, ?int $workflow, string $samples, ?array $review = null, ?string $token = null): View
    {
        $workflows = $this->fees->workflows()->orderBy('municipality_key')->orderByDesc('version')->get();

        return view('business-permits.renewal-fees', compact('yaml', 'selected', 'workflow', 'samples', 'review', 'token', 'workflows'));
    }
}
