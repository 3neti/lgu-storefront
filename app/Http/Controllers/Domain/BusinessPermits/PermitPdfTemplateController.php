<?php

namespace App\Http\Controllers\Domain\BusinessPermits;

use App\Domain\BusinessPermits\IpilPermitMailMerge;
use App\Domain\BusinessPermits\PermitPdfTemplates;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class PermitPdfTemplateController
{
    private const TEMPLATE_IMAGE_RULES = 'nullable|file|image|mimes:png,jpg,jpeg|max:5120|dimensions:max_width=4000,max_height=5000';

    private const INDEX = 'admin.permit-commissioning.templates.index';

    public function index(IpilPermitMailMerge $ipil): View
    {
        $versions = DB::table('permit_pdf_templates')->latest('id')->paginate(20, ['id', 'name', 'published_at']);
        $active = DB::table('permit_pdf_template_selection')->where('id', 1)->value('template_id');

        $sampleJson = json_encode($ipil->sample(), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

        $ipilFieldMap = $ipil->fieldMap();

        return view('business-permits.permit-pdf-templates', compact('versions', 'active', 'sampleJson', 'ipilFieldMap'));
    }

    public function ipilArtwork(): Response
    {
        return $this->specimenResponse(
            app(IpilPermitMailMerge::class)->artwork(),
            'ipil-reference-artwork.pdf',
        );
    }

    public function mergeIpil(Request $request, IpilPermitMailMerge $ipil): Response
    {
        $data = $request->validate([
            'merge_data' => 'required|string|max:12000',
            'placement' => 'sometimes|array',
            'template_image' => self::TEMPLATE_IMAGE_RULES,
            'signature_image' => 'nullable|file|image|mimes:png,jpg,jpeg|max:1024|dimensions:max_width=2000,max_height=2000',
        ]);

        return $this->specimenResponse($ipil->render($data['merge_data'], $ipil->layout($data['placement'] ?? []),
            $data['template_image'] ?? null, $data['signature_image'] ?? null), 'ipil-mail-merge-specimen.pdf');
    }

    public function saveIpilDraft(Request $request, IpilPermitMailMerge $ipil, PermitPdfTemplates $templates): RedirectResponse
    {
        $data = $request->validate(['draft_name' => 'required|string|max:120', 'placement' => 'required|array', 'template_image' => self::TEMPLATE_IMAGE_RULES]);
        $templates->store($data['draft_name'], $ipil->artwork($data['template_image'] ?? null), auth('admin')->id(), $ipil->layout($data['placement']));

        return redirect()->route(self::INDEX)->with('status', 'Layout saved as a draft. Open its specimen in Template versions to review before publishing.');
    }

    public function store(Request $request, PermitPdfTemplates $templates): RedirectResponse
    {
        $data = $request->validate(['name' => 'required|string|max:120', 'background' => 'required|file|mimes:pdf|max:5120']);
        $templates->store($data['name'], $data['background']->get(), auth('admin')->id());

        return redirect()->route(self::INDEX)->with('status', 'Draft saved. Open the merged preview before publishing.');
    }

    public function preview(Request $request, int $template, PermitPdfTemplates $templates): Response
    {
        $record = DB::table('permit_pdf_templates')->find($template);
        abort_unless($record, 404);
        $pdf = $templates->preview($record);
        $request->session()->put('permit-pdf-review.'.$template, [
            'actor' => auth('admin')->id(),
            'background' => $record->background_hash,
            'map' => $record->field_map_hash,
            'expires' => now()->addMinutes(30)->timestamp,
        ]);

        return $this->specimenResponse($pdf, 'permit-template-specimen.pdf');
    }

    private function specimenResponse(string $pdf, string $filename): Response
    {
        return response($pdf, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="'.$filename.'"',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function publish(Request $request, int $template, PermitPdfTemplates $templates): RedirectResponse
    {
        $request->validate(['reviewed' => 'accepted']);
        $record = DB::table('permit_pdf_templates')->find($template);
        abort_unless($record, 404);
        $review = $request->session()->pull('permit-pdf-review.'.$template);
        if (! $review || $review['actor'] !== auth('admin')->id() || $review['expires'] < now()->timestamp
            || ! hash_equals($record->background_hash, $review['background'])
            || ! hash_equals($record->field_map_hash, $review['map'])) {
            throw ValidationException::withMessages(['publish' => 'Open and review this version’s merged preview before publishing.']);
        }

        $templates->preview($record);
        DB::table('permit_pdf_templates')->where('id', $template)->whereNull('published_at')
            ->update(['published_at' => now(), 'published_by' => auth('admin')->id()]);

        return redirect()->route(self::INDEX)->with('status', 'Template published. Select it when ready to use it for issuance.');
    }

    public function select(int $template, PermitPdfTemplates $templates): RedirectResponse
    {
        $templates->select($template, auth('admin')->id());

        return redirect()->route(self::INDEX)->with('status', 'Template selected for new permit issuance.');
    }
}
