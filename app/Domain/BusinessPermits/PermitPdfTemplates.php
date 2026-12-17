<?php

namespace App\Domain\BusinessPermits;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PermitPdfTemplates
{
    public function __construct(private PermitPdfMerge $merge) {}

    public function active(): ?object
    {
        return DB::table('permit_pdf_template_selection as selection')
            ->join('permit_pdf_templates as template', 'template.id', '=', 'selection.template_id')
            ->where('selection.id', 1)->whereNotNull('template.published_at')->first(['template.*']);
    }

    public function store(string $name, string $background, int $actor, ?array $layout = null): int
    {
        $map = $layout ? json_encode($layout, JSON_THROW_ON_ERROR) : $this->merge->fieldMap();
        $draft = [
            'name' => $name,
            'background_base64' => base64_encode($background),
            'background_hash' => hash('sha256', $background),
            'field_map' => $map,
            'field_map_hash' => hash('sha256', $map),
            'created_by' => $actor,
            'created_at' => now(),
        ];
        $this->preview((object) $draft);

        return DB::table('permit_pdf_templates')->insertGetId($draft);
    }

    public function preview(object $version): string
    {
        $isIpil = json_decode($version->field_map, true, flags: JSON_THROW_ON_ERROR)['version'] === 'ipil-reference-v1';

        return $this->render($version, [
            'heading' => 'Business Permit',
            'municipality' => 'Sample Local Government Unit',
            'permit_number' => 'SAMPLE-2026-0001',
            'issued_on' => '2026-12-15',
            'valid_until' => '2026-12-31',
            'validity' => "2026-12-15 to\n2026-12-31",
            'statement' => $isIpil ? 'Permission is granted to conduct the listed business activities.'
                : 'Permission is granted to conduct the listed business activities subject to the applicable rules and conditions.',
            'business' => 'Sample Market and Food Trading',
            'owner' => 'Sample Business Owner',
            'address' => 'Unit 12, Second Floor, East Market Building, Corner Market Road and Riverside Avenue, Barangay Central, Sample City',
            'business_lines' => "Fresh Fish Retailer\nEgg Dealer",
            'signatory' => "Sample Signatory\nLocal Chief Executive",
            'receipt_number' => 'OR-SAMPLE-0001',
            'receipt' => 'OR-SAMPLE-0001 · 2026-12-15',
            'authorization' => 'AUTH-SAMPLE-0001',
        ]);
    }

    public function render(object $version, array $facts, ?string $verificationUrl = null): string
    {
        $background = base64_decode($version->background_base64, true);
        if ($background === false || ! hash_equals($version->background_hash, hash('sha256', $background))
            || ! hash_equals($version->field_map_hash, hash('sha256', $version->field_map))) {
            throw ValidationException::withMessages(['document' => 'The permit template failed its integrity check.']);
        }

        $layout = json_decode($version->field_map, true, flags: JSON_THROW_ON_ERROR);
        $priorPermitNumber = $facts['prior_permit_number'] ?? null;
        if ($layout['version'] === 'ipil-reference-v1') {
            if ($priorPermitNumber !== null) {
                $facts['conditions'] = "Prior permit: {$priorPermitNumber}\nValid from: {$facts['valid_from']}";
            }
            $facts += [
                'grant' => $facts['statement'],
                'business_name' => $facts['business'],
                'owner_name' => $facts['owner'],
                'business_address' => $facts['address'],
                'lines_of_business' => $facts['business_lines'],
                'conditions' => '',
                'signatory_name' => $facts['signatory'],
            ];

            return $this->merge->render($background, $version->field_map, $facts, $verificationUrl, IpilPermitMailMerge::SAMPLE_SIGNATURE);
        }

        if ($priorPermitNumber !== null) {
            $facts['statement'] = "Prior permit: {$priorPermitNumber}\n".$facts['statement'];
        }

        return $this->merge->render($background, $version->field_map, $facts, $verificationUrl);
    }

    public function select(int $id, int $actor): void
    {
        $record = DB::table('permit_pdf_templates')->whereNotNull('published_at')->find($id);
        if (! $record) {
            throw ValidationException::withMessages(['template' => 'Publish the permit template before selecting it.']);
        }
        $this->preview($record);

        DB::table('permit_pdf_template_selection')->upsert([[
            'id' => 1, 'template_id' => $id, 'selected_by' => $actor, 'selected_at' => now(),
        ]], ['id'], ['template_id', 'selected_by', 'selected_at']);
    }
}
