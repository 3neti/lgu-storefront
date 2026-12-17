<?php

namespace App\Domain\BusinessPermits;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PublicPermitVerification
{
    public function __construct(private PermitReleaseWorkflow $workflow) {}

    /** @param array<string, mixed> $facts */
    public static function fingerprint(array $facts): string
    {
        return hash('sha256', json_encode($facts, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    }

    /** @return array<string, string>|null */
    public function find(string $reference): ?array
    {
        if (! preg_match('/\A[a-f0-9]{32}\z/', $reference)) {
            return null;
        }
        $issuance = DB::table('business_permit_issuances as issuances')
            ->join('business_permit_authorizations as authorizations', 'authorizations.id', '=', 'issuances.authorization_id')
            ->where('issuances.verification_reference', $reference)->whereNotNull('authorizations.released_at')
            ->select('issuances.*', 'authorizations.application_id', 'authorizations.evidence_hash', 'authorizations.permit_number as released_number')->first();
        if (! $issuance || ! $issuance->verification_hash || $issuance->permit_number !== $issuance->released_number) {
            return null;
        }
        try {
            $source = $this->workflow->documentData($issuance->application_id);
        } catch (ValidationException) {
            return null;
        }
        $pdf = base64_decode($issuance->pdf_base64, true);
        if (! is_string($pdf) || ! str_starts_with($pdf, '%PDF-') || ! hash_equals($issuance->pdf_hash, hash('sha256', $pdf))) {
            return null;
        }
        $facts = self::facts($source['application'], $issuance, $issuance->evidence_hash, $reference, $source['priorPermitNumber'], $source['businessLines']);
        if (! hash_equals($issuance->verification_hash, self::fingerprint($facts))) {
            return null;
        }
        $today = now('Asia/Manila')->toDateString();
        $status = $today < $issuance->valid_from ? 'not_yet_started' : ($today > $issuance->valid_until ? 'expired' : 'within_dates');

        return ['business_name' => $facts['business_name'], 'classification' => $facts['classification'], 'permit_number' => $facts['permit_number'], 'municipality' => $facts['municipality'],
            'issued_on' => $facts['issued_on'], 'valid_from' => $facts['valid_from'], 'valid_until' => $facts['valid_until'], 'date_status' => $status]
            + array_intersect_key($facts, ['prior_permit_number' => true]);
    }

    /** @return array<string, string> */
    public static function facts(object $application, object $issuance, string $evidenceHash, string $reference, ?string $priorPermitNumber, array $businessLines): array
    {
        return ['reference' => $reference, 'business_name' => $application->business_name, 'classification' => $priorPermitNumber !== null && count($businessLines) > 1 ? implode(', ', $businessLines) : $application->fee_name,
            'permit_number' => $issuance->permit_number, 'municipality' => $issuance->municipality, 'issued_on' => $issuance->issued_on,
            'valid_from' => $issuance->valid_from, 'valid_until' => $issuance->valid_until, 'evidence_hash' => $evidenceHash, 'pdf_hash' => $issuance->pdf_hash]
            + ($priorPermitNumber === null ? [] : ['prior_permit_number' => $priorPermitNumber]);
    }
}
