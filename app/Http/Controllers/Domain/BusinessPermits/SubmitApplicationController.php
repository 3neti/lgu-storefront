<?php

namespace App\Http\Controllers\Domain\BusinessPermits;

use App\Domain\BusinessPermits\ApplicationStatus;
use App\Domain\BusinessPermits\ApplicationWorkflow;
use App\Domain\BusinessPermits\BusinessPermitApplication;
use App\Domain\BusinessPermits\InstantCheckout;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;

class SubmitApplicationController extends Controller
{
    public function __invoke(BusinessPermitApplication $businessPermit, ApplicationWorkflow $workflow): RedirectResponse
    {
        $customer = auth()->guard('customer')->user();
        $instant = app(InstantCheckout::class);
        $payment = DB::transaction(function () use ($workflow, $instant, $businessPermit, $customer) {
            $draft = BusinessPermitApplication::query()->lockForUpdate()->findOrFail($businessPermit->id);
            $policy = $draft->status === ApplicationStatus::Draft ? $instant->policy($draft->fee_sku) : null;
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
