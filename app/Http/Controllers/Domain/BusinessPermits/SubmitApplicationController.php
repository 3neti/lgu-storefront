<?php

namespace App\Http\Controllers\Domain\BusinessPermits;

use App\Domain\BusinessPermits\ApplicationWorkflow;
use App\Domain\BusinessPermits\BusinessPermitApplication;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;

class SubmitApplicationController extends Controller
{
    public function __invoke(BusinessPermitApplication $businessPermit, ApplicationWorkflow $workflow): RedirectResponse
    {
        $customer = auth()->guard('customer')->user();
        $workflow->submit($businessPermit->id, $customer->id, trim($customer->first_name.' '.$customer->last_name));

        return redirect()->route('business-permits.edit', $businessPermit)->with('status', 'Your application has been submitted for review.');
    }
}
