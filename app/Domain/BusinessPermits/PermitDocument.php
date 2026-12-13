<?php

namespace App\Domain\BusinessPermits;

use Barryvdh\DomPDF\Facade\Pdf;

class PermitDocument
{
    public function __construct(private PermitReleaseWorkflow $workflow) {}

    public function render(int $applicationId, bool $releasedOnly = false): string
    {
        $data = $this->workflow->documentData($applicationId);
        abort_if($releasedOnly && ! $data['authorization']->released_at, 404);

        return Pdf::loadView('business-permits.permit-document', $data)->setPaper('a4')->setOption(['isRemoteEnabled' => false, 'isPhpEnabled' => false])->output();
    }
}
