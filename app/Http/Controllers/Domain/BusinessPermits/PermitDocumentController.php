<?php

namespace App\Http\Controllers\Domain\BusinessPermits;

use App\Domain\BusinessPermits\BusinessPermitApplication;
use App\Domain\BusinessPermits\InstantCheckout;
use App\Domain\BusinessPermits\PermitDocument;
use App\Http\Controllers\Controller;
use Illuminate\Http\Response;

class PermitDocumentController extends Controller
{
    public function staff(int $application, PermitDocument $document): Response
    {
        return $this->pdfResponse($document->render($application));
    }

    public function customer(BusinessPermitApplication $businessPermit, PermitDocument $document): Response
    {
        abort_unless($businessPermit->customer_id === auth()->guard('customer')->id(), 404);

        return $this->pdfResponse($document->render($businessPermit->id, true));
    }

    public function receipt(BusinessPermitApplication $businessPermit, InstantCheckout $instant): Response
    {
        abort_unless($businessPermit->customer_id === auth()->guard('customer')->id(), 404);

        return response($instant->receipt($businessPermit->id), 200, [
            'Content-Type' => 'application/pdf', 'Content-Disposition' => 'attachment; filename="official-receipt.pdf"',
            'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    private function pdfResponse(string $pdf): Response
    {
        return response($pdf, 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'inline; filename="permit-record.pdf"', 'Cache-Control' => 'private, no-store, max-age=0', 'X-Content-Type-Options' => 'nosniff']);
    }
}
