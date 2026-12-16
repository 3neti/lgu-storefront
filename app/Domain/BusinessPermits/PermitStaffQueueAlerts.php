<?php

namespace App\Domain\BusinessPermits;

use Illuminate\Support\Facades\DB;

class PermitStaffQueueAlerts
{
    public function forStaff(int $staff): array
    {
        $alerts = [];

        if (bouncer()->hasPermission('business-permits')) {
            $alerts[] = [
                'label' => 'Applications awaiting review',
                'route' => 'admin.business-permits.index',
                'count' => BusinessPermitApplication::query()
                    ->whereIn('status', [ApplicationStatus::Submitted->value, ApplicationStatus::UnderReview->value])->count(),
            ];
        }

        if (bouncer()->hasPermission('permit-assessments')) {
            $assessments = DB::table('business_permit_assessments')
                ->where('prepared_by', '<>', $staff)->where('submitted_by', '<>', $staff);

            if (bouncer()->hasPermission('permit-assessments.verify')) {
                $alerts[] = [
                    'label' => 'Assessments awaiting verification',
                    'route' => 'admin.permit-assessments.index',
                    'count' => (clone $assessments)->where('status', 'submitted')->count(),
                ];
            }

            if (bouncer()->hasPermission('permit-assessments.approve')) {
                $alerts[] = [
                    'label' => 'Assessments awaiting approval',
                    'route' => 'admin.permit-assessments.index',
                    'count' => (clone $assessments)->where('verified_by', '<>', $staff)->where('status', 'verified')->count(),
                ];
            }
        }

        return array_filter($alerts, fn (array $alert): bool => $alert['count'] > 0);
    }
}
