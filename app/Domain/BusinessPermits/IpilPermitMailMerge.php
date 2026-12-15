<?php

namespace App\Domain\BusinessPermits;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use JsonException;
use Mpdf\Mpdf;
use Mpdf\Output\Destination;

class IpilPermitMailMerge
{
    // Fictional pen strokes drawn for the specimen, with the same aspect ratio as the slot.
    public const SAMPLE_SIGNATURE = <<<'SVG'
        <svg xmlns="http://www.w3.org/2000/svg" width="440" height="110" viewBox="0 0 440 110">
            <path d="M12 83 C61 83 103 41 86 19 C71 0 21 31 39 46 C49 55 83 46 84 60 C86 76 53 96 28 90 M89 79 C117 45 141 48 128 68 C117 90 140 87 159 58 C152 74 153 87 167 78 C185 64 199 61 194 77 C211 48 230 53 221 69 C215 83 231 80 248 61 M256 77 C266 55 285 47 286 61 C288 73 264 90 264 76 C271 55 300 52 310 62 M295 80 C307 71 324 63 348 63 M23 102 C135 89 267 94 430 82"
                fill="none" stroke="#25376b" stroke-width="4" stroke-linecap="round" stroke-linejoin="round"/>
        </svg>
        SVG;

    public function __construct(private PermitPdfMerge $merge) {}

    public function sample(): array
    {
        return [
            'permit_number' => 'SPECIMEN-0001',
            'issued_on' => '2026-12-15',
            'valid_until' => '2026-12-31',
            'business_name' => 'Sample Market Trading',
            'owner_name' => 'Sample Business Owner',
            'business_address' => 'Unit 12, Second Floor, Sample Market Building, Barangay Central',
            'lines_of_business' => ['Fresh Fish Retailer', 'Egg Dealer'],
            'conditions' => 'This specimen is for layout review only.',
            'signatory_name' => 'Sample Signatory',
            'official_receipts' => [
                ['group' => 'Mayor’s Permit fees', 'number' => 'OR-SAMPLE-0001'],
                ['group' => 'Engineering fees', 'number' => 'OR-SAMPLE-0002'],
                ['group' => 'Health fees', 'number' => 'OR-SAMPLE-0003'],
            ],
        ];
    }

    public function render(string $json, array $layout, ?UploadedFile $template = null, ?UploadedFile $signature = null): string
    {
        try {
            $decoded = json_decode($json, associative: true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw ValidationException::withMessages(['merge_data' => 'Enter valid JSON. Use double quotes around field names and text values.']);
        }
        if (! is_array($decoded) || array_is_list($decoded) || array_diff_key($decoded, $this->sample() + ['receipt_number' => null])) {
            throw ValidationException::withMessages(['merge_data' => 'Use the JSON fields shown in the sample.']);
        }
        $validation = Validator::make($decoded, [
            'permit_number' => 'required|string|max:40',
            'issued_on' => 'required|date_format:Y-m-d',
            'valid_until' => 'required|date_format:Y-m-d|after_or_equal:issued_on',
            'business_name' => 'required|string|max:160',
            'owner_name' => 'required|string|max:140',
            'business_address' => 'required|string|max:300',
            'lines_of_business' => 'required|array|list|min:1|max:5',
            'lines_of_business.*' => 'required|string|max:100',
            'conditions' => 'nullable|string|max:400',
            'signatory_name' => 'required|string|max:100',
            'receipt_number' => 'required_without:official_receipts|prohibits:official_receipts|string|max:100',
            'official_receipts' => 'required_without:receipt_number|array|list|min:1|max:8',
            'official_receipts.*' => 'required|array:group,number,series',
            'official_receipts.*.group' => 'required|string|max:75',
            'official_receipts.*.number' => 'required|string|max:100|distinct',
            'official_receipts.*.series' => 'nullable|string|max:30',
        ]);
        if ($validation->fails()) {
            throw ValidationException::withMessages(['merge_data' => $validation->errors()->all()]);
        }
        $facts = $validation->validated();
        $facts['receipt_number'] ??= self::receiptReferences($facts['official_receipts']);
        $facts['conditions'] ??= '';
        $facts['lines_of_business'] = implode("\n", $facts['lines_of_business']);
        $facts['heading'] = 'BUSINESS PERMIT';
        $facts['grant'] = 'Permission is granted to conduct the listed business activities.';
        $artwork = $this->artwork($template);

        return $this->merge->render($artwork, json_encode($layout, JSON_THROW_ON_ERROR), $facts, sampleSignature: $signature?->get() ?? self::SAMPLE_SIGNATURE);
    }

    /** @param list<array{number: string, group?: string, series?: ?string}> $receipts */
    public static function receiptReferences(array $receipts): string
    {
        return implode("\n", array_map(function (array $receipt): string {
            $number = $receipt['number'];
            if (! empty($receipt['series'])) {
                $number .= ' ('.$receipt['series'].')';
            }

            return isset($receipt['group']) ? $receipt['group'].': '.$number : $number;
        }, $receipts));
    }

    public function artwork(?UploadedFile $image = null): string
    {
        if ($image === null) {
            return file_get_contents(resource_path('reference/permit-designs/ipil-reference-artwork.pdf'));
        }

        $bytes = $image->get();
        [$width, $height] = getimagesizefromstring($bytes);
        $pageWidth = min(210, 297 * $width / $height);
        $pageHeight = $pageWidth * $height / $width;
        $pdf = new Mpdf(['format' => 'A4', 'tempDir' => storage_path('app/permit-pdf-cache')]);
        $pdf->AddPage();
        $pdf->imageVars['custom-permit-artwork'] = $bytes;
        if (! $pdf->Image('var:custom-permit-artwork', (210 - $pageWidth) / 2, (297 - $pageHeight) / 2, $pageWidth, $pageHeight, constrain: false)) {
            throw ValidationException::withMessages(['template_image' => 'The artwork could not be rendered. Export it as PNG or JPEG and try again.']);
        }

        return $pdf->Output('', Destination::STRING_RETURN);
    }

    public function layout(array $input): array
    {
        $map = $this->fieldMap();
        if ($input === []) {
            return $map;
        }

        foreach ($map['fields'] as $key => [$label]) {
            [$left, $top, $width, $lines, $font] = $this->numbers($input[$key] ?? null, [
                'numeric|between:0,205', 'numeric|between:10,285', 'numeric|between:5,210',
                'integer|between:1,12', 'numeric|between:6,36',
            ], $key);
            if ($left + $width > 210 || $top + ($lines - 1) * $font * 0.45 > 290) {
                throw ValidationException::withMessages(['placement' => "The {$key} field extends past the A4 page."]);
            }
            $map['fields'][$key] = [$label, $left, $top, $width, (int) $lines, $font];
        }

        [$x, $y, $width, $height] = $this->numbers($input['signature'] ?? null, [
            'numeric|between:0,205', 'numeric|between:0,292', 'numeric|between:5,160', 'numeric|between:5,80',
        ], 'signature');
        if ($x + $width > 210 || $y + $height > 297) {
            throw ValidationException::withMessages(['placement' => 'The signature slot extends past the A4 page.']);
        }
        $map['signature'] = [$x, $y, $width, $height];

        [$x, $y, $size] = $this->numbers($input['qr'] ?? null, [
            'numeric|between:0,195', 'numeric|between:0,275', 'numeric|between:15,55',
        ], 'verification QR');
        if ($x + max($size, 24) > 210 || $y + $size + 5 > 297) {
            throw ValidationException::withMessages(['placement' => 'The verification QR or its label extends past the A4 page.']);
        }
        $map['qr'] = [$x, $y, $size];

        return $map;
    }

    private function numbers(mixed $values, array $rules, string $field): array
    {
        if (! is_array($values) || array_keys($values) !== array_keys($rules)) {
            throw ValidationException::withMessages(['placement' => "Enter every placement value for {$field}."]);
        }
        $validator = Validator::make($values, array_map(fn ($rule) => 'required|'.$rule, $rules));
        if ($validator->fails()) {
            throw ValidationException::withMessages(['placement' => "Check the placement values for {$field}."]);
        }

        return array_map('floatval', $values);
    }

    public function fieldMap(): array
    {
        return [
            'version' => 'ipil-reference-v1',
            'fields' => [
                'heading' => ['', 63, 42, 140, 1, 26],
                'permit_number' => ['Business permit no.', 14, 65, 51, 2, 10],
                'issued_on' => ['Date issued', 79, 65, 48, 1, 11],
                'valid_until' => ['Valid until', 145, 65, 51, 1, 11],
                'grant' => ['', 40, 76, 150, 1, 10],
                'business_name' => ['Business name', 14, 90, 182, 2, 12],
                'owner_name' => ['Owner or operator', 14, 109, 182, 2, 11],
                'business_address' => ['Business address', 14, 128, 182, 3, 10],
                'lines_of_business' => ['Lines of business', 14, 151, 182, 5, 10],
                'conditions' => ['Conditions', 14, 185, 182, 4, 10],
                'signatory_name' => ['Municipal signatory', 88, 219, 96, 2, 11],
                'receipt_number' => ['Official receipts', 45, 244, 104, 4, 10],
            ],
            'qr' => [16, 245, 21],
            'specimen' => [62, 51],
            'signature' => [88, 200, 44, 11],
            'signature_note' => [45, 268],
        ];
    }
}
