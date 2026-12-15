<?php

namespace App\Http\Controllers\Domain\BusinessPermits;

use App\Domain\BusinessPermits\ApplicationStatus;
use App\Domain\BusinessPermits\ApplicationWorkflow;
use App\Domain\BusinessPermits\BusinessPermitApplication;
use App\Domain\BusinessPermits\FixedBusinessFees;
use App\Domain\BusinessPermits\InstantCheckout;
use App\Domain\BusinessPermits\PermitRulePin;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class SubmitApplicationController extends Controller
{
    public function __invoke(Request $request, BusinessPermitApplication $businessPermit, ApplicationWorkflow $workflow): RedirectResponse
    {
        $customer = auth()->guard('customer')->user();
        $instant = app(InstantCheckout::class);
        $input = $request->validate([
            'premises_altered' => 'sometimes|nullable|in:yes,no',
            'second_business' => 'nullable|string|max:80',
        ]);
        $answer = $input['premises_altered'] ?? null;
        $payment = DB::transaction(function () use ($workflow, $instant, $businessPermit, $customer, $answer, $input) {
            $draft = BusinessPermitApplication::query()->lockForUpdate()->findOrFail($businessPermit->id);
            abort_unless($draft->customer_id === $customer->id, 404);
            app(FixedBusinessFees::class)->pin($draft, $input['second_business'] ?? null);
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
}
