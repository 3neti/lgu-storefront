<?php

namespace App\Http\Controllers\Domain\BusinessPermits;

use App\Domain\BusinessPermits\ApplicationStatus;
use App\Domain\BusinessPermits\ApplicationWorkflow;
use App\Domain\BusinessPermits\BusinessPermitApplication;
use App\Domain\BusinessPermits\FixedBusinessFees;
use App\Domain\BusinessPermits\InstantCheckout;
use App\Domain\BusinessPermits\PermitDeclaration;
use App\Domain\BusinessPermits\PermitRenewals;
use App\Domain\BusinessPermits\PermitRulePin;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class SubmitApplicationController extends Controller
{
    public function review(Request $request, BusinessPermitApplication $businessPermit, PermitDeclaration $declarations): View|RedirectResponse
    {
        abort_unless((int) $businessPermit->customer_id === (int) auth('customer')->id(), 404);
        try {
            $input = $request->validate(['premises_altered' => 'nullable|in:yes,no', 'second_business' => 'nullable|string|max:80']);
            $declaration = $declarations->prepare($businessPermit, $input);
        } catch (ValidationException $exception) {
            return redirect()->route('business-permits.edit', $businessPermit)->withErrors($exception->errors())->withInput();
        }

        return view('business-permits.declaration', [
            'application' => $businessPermit, 'declaration' => $declaration,
            'supportingDocuments' => $this->walkthroughDocuments($businessPermit),
            'reviewToken' => $declarations->reviewToken($declaration),
        ]);
    }

    public function __invoke(Request $request, BusinessPermitApplication $businessPermit, ApplicationWorkflow $workflow, PermitDeclaration $declarations): RedirectResponse
    {
        $customer = auth()->guard('customer')->user();
        $instant = app(InstantCheckout::class);
        $input = $request->validate([
            'premises_altered' => 'sometimes|nullable|in:yes,no',
            'second_business' => 'nullable|string|max:80',
            'review_token' => 'nullable|string|size:64',
            'signature' => 'nullable|string|max:220000',
            'undertaking' => 'sometimes|accepted',
        ]);
        abort_unless((int) $businessPermit->customer_id === (int) $customer->id, 404);
        $documents = [];
        foreach ($this->walkthroughDocuments($businessPermit) as $key => $label) {
            $field = 'supporting_documents.'.$key;
            $request->validate([$field => 'required|file|mimetypes:application/pdf|max:512'], [], [$field => strtolower($label)]);
            $bytes = $request->file($field)->get();
            $documents[$key] = ['label' => $label, 'sha256' => hash('sha256', $bytes), 'pdf_base64' => base64_encode($bytes)];
        }
        $payment = DB::transaction(function () use ($workflow, $instant, $businessPermit, $customer, $input, $declarations, $documents) {
            $draft = BusinessPermitApplication::query()->lockForUpdate()->findOrFail($businessPermit->id);
            abort_unless($draft->customer_id === $customer->id, 404);
            if ($draft->isRenewal()) {
                $declaration = $declarations->prepare($draft, $input);
                $declarations->record($declaration, $input);
                app(PermitRenewals::class)->pin($draft, $declaration);
                $workflow->submit($draft->id, $customer->id, trim($customer->first_name.' '.$customer->last_name));

                return null;
            }

            $answer = $input['premises_altered'] ?? null;
            $second = $input['second_business'] ?? null;
            $declaration = null;
            if ($draft->question_revision_id) {
                $declaration = $declarations->prepare($draft, $input);
                $declarations->record($declaration, $input, $documents);
                $answer = $declaration['premises_altered'];
                $second = $declaration['second_business'];
            }
            app(FixedBusinessFees::class)->pin($draft, $second, $declaration);
            $pin = app(PermitRulePin::class)->pin($draft, filled($answer) ? $answer === 'yes' : null);
            $policy = empty($pin['fixed_business_lines']) && empty($pin['tasks']) && $draft->status === ApplicationStatus::Draft ? $instant->policy($draft->fee_sku, $pin['pilot_activation_id'] ?? null) : null;
            if ($policy) {
                return $instant->begin($draft->id, $customer->id, trim($customer->first_name.' '.$customer->last_name));
            }
            $workflow->submit($draft->id, $customer->id, trim($customer->first_name.' '.$customer->last_name));

            return null;
        });
        if ($payment) {
            return redirect()->route('business-permits.payment.show', $payment);
        }

        return redirect()->route('business-permits.edit', $businessPermit)->with('status', 'Your application has been submitted for review.');
    }

    private function walkthroughDocuments(BusinessPermitApplication $application): array
    {
        return app()->environment('testing') && config('permit-walkthrough.supporting_documents')
            && $application->question_revision_id && ! $application->isRenewal()
            ? PermitDeclaration::WALKTHROUGH_DOCUMENTS
            : [];
    }
}
