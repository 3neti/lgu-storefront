<?php

namespace App\Domain\BusinessPermits;

use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use SimpleSoftwareIO\QrCode\Generator;

class PermitIssuanceWorkflow
{
    public function __construct(private PermitReleaseWorkflow $workflow, private PermitPdfTemplates $templates) {}

    /** @param array<string, mixed> $input */
    public function issue(int $applicationId, array $input, int $staffId, string $staffName): int
    {
        $data = Validator::make($input, [
            'permit_number' => ['required', 'string', 'max:100', 'regex:/\A[A-Za-z0-9][A-Za-z0-9\/-]*\z/'],
            'issued_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'valid_from' => ['required', 'date_format:Y-m-d', 'after_or_equal:issued_on'],
            'valid_until' => ['required', 'date_format:Y-m-d', 'after_or_equal:valid_from'],
            'municipality' => ['required', 'string', 'max:100'], 'signatory_name' => ['required', 'string', 'max:100'],
            'signatory_title' => ['required', 'string', 'max:100'], 'heading' => ['required', 'string', 'max:80'],
            'statement' => ['required', 'string', 'max:500'], 'issue_confirmed' => ['accepted'],
        ])->validate();
        $data['permit_number'] = strtoupper(trim($data['permit_number']));
        foreach (['municipality', 'signatory_name', 'signatory_title', 'heading', 'statement'] as $key) {
            $data[$key] = trim($data[$key]);
            if ($data[$key] === '') {
                throw ValidationException::withMessages([$key => 'This field is required.']);
            }
        }
        try {
            return DB::transaction(function () use ($applicationId, $data, $staffId, $staffName) {
                $source = $this->workflow->documentData($applicationId);
                $authorization = $source['authorization'];
                $existing = DB::table('business_permit_issuances')->where('authorization_id', $authorization->id)->first();
                if ($existing) {
                    throw ValidationException::withMessages(['issuance' => 'This permit has already been issued.']);
                }
                if ($authorization->released_at) {
                    throw ValidationException::withMessages(['issuance' => 'Previously released records require a separate migration process.']);
                }
                if (DB::table('business_permit_authorizations')->where('permit_number', $data['permit_number'])->exists()) {
                    throw ValidationException::withMessages(['permit_number' => 'This permit number is already recorded.']);
                }
                $building = $source['application']->fee_sku === BuildingPermits::SKU;
                if ($building) {
                    $data['heading'] = 'Building Permit';
                    $data['statement'] = 'Development specimen. '.$data['statement'];
                }
                $template = ['version' => 'municipal-permit-v2', 'municipality' => $data['municipality'], 'heading' => $data['heading'], 'statement' => $data['statement']];
                $reference = bin2hex(random_bytes(16));
                $verificationUrl = rtrim((string) config('app.url'), '/').route('permits.verify', ['reference' => $reference], false);
                $receiptReferences = IpilPermitMailMerge::receiptReferences(array_map(fn ($receipt) => [
                    'number' => $receipt->receipt_number,
                ] + ($receipt->receipt_group === ReceiptGroups::GENERAL ? [] : ['group' => ReceiptGroups::label($receipt->receipt_group)]), $source['receipts']));
                $priorPermitNumber = $source['priorPermitNumber'];
                if ($priorPermitNumber !== null) {
                    $template['prior_permit_number'] = $priorPermitNumber;
                }
                $selected = $building ? null : $this->templates->active();
                if ($building) {
                    $pin = app(PermitRulePin::class)->find($source['application']->id)['building']['template'] ?? null;
                    if ($pin) {
                        $selected = DB::table('permit_pdf_templates')->whereNotNull('published_at')->find($pin['id']);
                        if (! $selected || $selected->background_hash !== $pin['background_hash'] || $selected->field_map_hash !== $pin['field_map_hash']) {
                            throw ValidationException::withMessages(['document' => 'The pinned Building Permit template failed its integrity check.']);
                        }
                    }
                }
                if ($selected) {
                    $template['version'] = 'merged-permit-v1';
                    $template['admin_version_id'] = $selected->id;
                    $template['background_hash'] = $selected->background_hash;
                    $template['field_map_hash'] = $selected->field_map_hash;
                    $application = $source['application'];
                    $statement = $data['statement'];
                    if ($correction = $source['buildingTreasuryCorrection']) {
                        $statement .= sprintf(' Treasury %s %s. Reconciled total PHP %s.',
                            $correction['disposition'], $correction['reference'], number_format($correction['revised_minor'] / 100, 2));
                    }
                    $pdf = $this->templates->render($selected, [
                        'heading' => $data['heading'], 'municipality' => $data['municipality'],
                        'permit_number' => $data['permit_number'], 'issued_on' => $data['issued_on'],
                        'valid_until' => $data['valid_until'],
                        'validity' => $data['valid_from'].' to '.$data['valid_until'],
                        'statement' => $statement,
                        'prior_permit_number' => $priorPermitNumber,
                        'valid_from' => $data['valid_from'],
                        'business' => $application->business_name, 'owner' => $application->owner_name,
                        'address' => $application->business_address,
                        'business_lines' => implode("\n", $source['businessLines']),
                        'signatory' => $data['signatory_name']."\n".$data['signatory_title'],
                        'receipt_number' => $receiptReferences,
                        'receipt' => count($source['receipts']) === 1 ? $receiptReferences.' · '.$source['receipt']->receipt_date : $receiptReferences,
                        'authorization' => $authorization->authorization_reference,
                    ], $verificationUrl);
                } else {
                    $verificationQr = base64_encode((string) (new Generator)->format('svg')->size(240)->margin(4)->errorCorrection('M')->generate($verificationUrl));
                    $pdf = Pdf::loadView('business-permits.official-permit', [...$source, 'details' => $data, 'template' => $template, 'verificationUrl' => $verificationUrl, 'verificationQr' => $verificationQr])->setPaper('a4')->setOption(['isRemoteEnabled' => false, 'isPhpEnabled' => false])->output();
                }
                $templateJson = json_encode($template, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
                if (! str_starts_with($pdf, '%PDF-')) {
                    throw new \RuntimeException('The permit PDF could not be generated.');
                }

                $verificationFacts = PublicPermitVerification::facts($source['application'], (object) [...$data, 'pdf_hash' => hash('sha256', $pdf)], $authorization->evidence_hash, $reference, $priorPermitNumber, $source['businessLines']);

                $id = DB::table('business_permit_issuances')->insertGetId([
                    'authorization_id' => $authorization->id, 'permit_number' => $data['permit_number'], 'issued_on' => $data['issued_on'],
                    'valid_from' => $data['valid_from'], 'valid_until' => $data['valid_until'], 'municipality' => $data['municipality'],
                    'signatory_name' => $data['signatory_name'], 'signatory_title' => $data['signatory_title'],
                    'template_snapshot' => $templateJson, 'template_hash' => hash('sha256', $templateJson),
                    'pdf_base64' => base64_encode($pdf), 'pdf_hash' => hash('sha256', $pdf), 'issued_by' => $staffId, 'issued_by_name' => $staffName, 'issued_at' => now(),
                    'verification_reference' => $reference, 'verification_hash' => PublicPermitVerification::fingerprint($verificationFacts),
                ]);
                app(StaffWorkflowExecution::class)->record((int) $applicationId, 'issue_permit', 'issued', $id);

                return $id;
            });
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['permit_number' => 'This permit number is already in use or this permit is already issued.']);
        }
    }
}
