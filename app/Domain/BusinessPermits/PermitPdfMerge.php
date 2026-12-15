<?php

namespace App\Domain\BusinessPermits;

use Illuminate\Validation\ValidationException;
use Mpdf\Mpdf;
use Mpdf\Output\Destination;
use setasign\Fpdi\PdfParser\StreamReader;
use SimpleSoftwareIO\QrCode\Generator;

class PermitPdfMerge
{
    /** Text slots are [label, left, baseline, width, maximum lines, font size]. Positions are in mm. */
    public function fieldMap(): string
    {
        return json_encode([
            'version' => 'a4-permit-v1',
            'fields' => [
                'heading' => ['', 20, 43, 170, 1, 23],
                'municipality' => ['', 20, 54, 170, 1, 12],
                'permit_number' => ['Permit number', 20, 73, 53, 2, 11],
                'issued_on' => ['Date issued', 80, 73, 48, 1, 11],
                'validity' => ['Validity', 135, 73, 55, 2, 10],
                'statement' => ['', 20, 96, 170, 4, 10],
                'business' => ['Business name', 20, 128, 170, 2, 14],
                'owner' => ['Owner or representative', 20, 151, 170, 2, 11],
                'address' => ['Business address', 20, 174, 170, 3, 11],
                'business_lines' => ['Lines of business', 20, 202, 170, 3, 11],
                'signatory' => ['Authorized signatory', 105, 230, 85, 3, 11],
                'receipt' => ['Official receipt', 20, 230, 77, 2, 10],
                'authorization' => ['Authorization reference', 20, 250, 77, 2, 10],
            ],
            'qr' => [158, 250, 27],
        ], JSON_THROW_ON_ERROR);
    }

    public function render(string $background, string $map, array $facts, ?string $verificationUrl = null, ?string $sampleSignature = null): string
    {
        $layout = json_decode($map, true, flags: JSON_THROW_ON_ERROR);
        $pdf = new Mpdf(['format' => 'A4', 'default_font' => 'dejavusans', 'tempDir' => storage_path('app/permit-pdf-cache')]);
        try {
            if ($pdf->setSourceFile(StreamReader::createByString($background)) !== 1) {
                throw new \RuntimeException('Expected one page.');
            }
            $page = $pdf->importPage(1);
            $size = $pdf->getTemplateSize($page);
            if (abs($size['width'] - 210) > 1 || abs($size['height'] - 297) > 1) {
                throw new \RuntimeException('Expected A4 portrait.');
            }
            $pdf->AddPage();
            $pdf->useTemplate($page, 0, 0, 210, 297);
        } catch (\Exception $e) {
            throw ValidationException::withMessages(['background' => 'Upload a readable, unencrypted, single-page A4 portrait PDF. If needed, export the artwork as a new PDF and try again.']);
        }

        $pdf->SetTextColor(25, 46, 64);
        $receiptAppendix = null;
        foreach ($layout['fields'] as $key => [$label, $x, $y, $width, $limit, $fontSize]) {
            if ($label !== '') {
                $pdf->SetFont('dejavusans', 'B', 8);
                $pdf->Text($x, $y - 6, $label);
            }
            $pdf->SetFont('dejavusans', '', $fontSize);
            $value = $facts[$key];
            $canContinue = $verificationUrl !== null && in_array($key, ['receipt', 'receipt_number'], true);
            try {
                $lines = $this->wrap($pdf, $value, $width);
            } catch (ValidationException $exception) {
                if (! $canContinue) {
                    throw $exception;
                }
                $lines = [];
            }
            if ($canContinue && ($lines === [] || count($lines) > $limit)) {
                $receiptAppendix = $value;
                $lines = $this->wrap($pdf, 'See attached receipt references.', $width);
            }
            if (count($lines) > $limit) {
                throw ValidationException::withMessages(['document' => ($label ?: ucfirst($key)).' exceeds its space on the selected permit template.']);
            }
            foreach ($lines as $index => $line) {
                $pdf->Text($x, $y + $index * $fontSize * 0.45, $line);
            }
        }

        [$x, $y, $size] = $layout['qr'];
        $specimen = $verificationUrl === null;
        $verificationUrl ??= 'https://example.invalid/permit-specimen';
        $pdf->imageVars['permit-qr'] = (string) (new Generator)->format('svg')->size(240)->margin(4)->errorCorrection('M')->generate($verificationUrl);
        if (! $pdf->Image('var:permit-qr', $x, $y, $size, $size, 'svg')) {
            throw ValidationException::withMessages(['document' => 'The verification QR could not be placed on the permit.']);
        }
        if ($specimen && $sampleSignature !== null) {
            [$signatureX, $signatureY, $width, $height] = $layout['signature'];
            $pdf->imageVars['permit-sample-signature'] = $sampleSignature;
            $image = str_starts_with($sampleSignature, '<svg') ? null : getimagesizefromstring($sampleSignature);
            $ratio = $image ? $image[0] / $image[1] : 4;
            $imageWidth = min($width, $height * $ratio);
            $imageHeight = $imageWidth / $ratio;
            $imageX = $signatureX + ($width - $imageWidth) / 2;
            $imageY = $signatureY + ($height - $imageHeight) / 2;
            if (! $pdf->Image('var:permit-sample-signature', $imageX, $imageY, $imageWidth, $imageHeight, $image ? '' : 'svg')) {
                throw ValidationException::withMessages(['document' => 'The sample signature could not be placed on the permit.']);
            }
        }

        if ($specimen) {
            $pdf->SetFont('dejavusans', 'B', 10);
            $pdf->SetTextColor(145, 26, 38);
            [$stampX, $stampY] = $layout['specimen'] ?? [20, 279];
            $pdf->Text($stampX, $stampY, 'SPECIMEN - NOT VALID FOR USE');
        }

        $pdf->SetFont('dejavusans', '', 8);
        $pdf->SetTextColor(25, 46, 64);
        $pdf->Text($x, $y + $size + 5, $specimen ? 'Sample QR' : 'Scan to verify');
        [$noteX, $noteY] = $layout['signature_note'] ?? [20, 270];
        $pdf->Text($noteX, $noteY, $specimen && $sampleSignature !== null
            ? 'Sample facsimile for placement review only.'
            : 'Signature of the authorized signatory is required.');

        if ($receiptAppendix !== null) {
            $pdf->AddPage();
            $pdf->SetFont('dejavusans', 'B', 15);
            $pdf->MultiCell(0, 8, 'Official receipts · Permit '.$facts['permit_number']);
            $pdf->SetFont('dejavusans', '', 10);
            $pdf->MultiCell(0, 6, $receiptAppendix);
        }

        return $pdf->Output('', Destination::STRING_RETURN);
    }

    private function wrap(Mpdf $pdf, string $text, float $width): array
    {
        $lines = [];
        foreach (preg_split('/\R/u', trim($text)) as $paragraph) {
            $line = '';
            foreach (preg_split('/\s+/u', trim($paragraph), -1, PREG_SPLIT_NO_EMPTY) as $word) {
                if ($pdf->GetStringWidth($word) > $width) {
                    throw ValidationException::withMessages(['document' => 'A value contains an unbroken word that exceeds the selected permit template.']);
                }
                $combined = trim($line.' '.$word);
                if ($pdf->GetStringWidth($combined) > $width) {
                    $lines[] = $line;
                    $line = $word;
                } else {
                    $line = $combined;
                }
            }
            $lines[] = $line;
        }

        return $lines;
    }
}
