<?php

namespace App\Domain\BusinessPermits;

use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PermitDocument
{
    public function __construct(private PermitReleaseWorkflow $workflow) {}

    public function render(int $applicationId, bool $releasedOnly = false): string
    {
        abort_if($releasedOnly && ! DB::table('business_permit_authorizations')
            ->where('application_id', $applicationId)->whereNotNull('released_at')->exists(), 404);

        $data = $this->workflow->documentData($applicationId);

        $issuance = DB::table('business_permit_issuances')->where('authorization_id', $data['authorization']->id)->first();
        if ($issuance) {
            $pdf = base64_decode($issuance->pdf_base64, true);
            if (! is_string($pdf) || ! str_starts_with($pdf, '%PDF-') || ! hash_equals($issuance->pdf_hash, hash('sha256', $pdf))) {
                throw ValidationException::withMessages(['document' => 'The issued document failed its integrity check.']);
            }

            return $pdf;
        }

        return Pdf::loadView('business-permits.permit-document', $data)->setPaper('a4')->setOption(['isRemoteEnabled' => false, 'isPhpEnabled' => false])->output();
    }
}
