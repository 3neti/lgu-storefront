<?php

namespace App\Http\Controllers\Domain\BusinessPermits;

use App\Domain\BusinessPermits\BuildingDocumentCorrections;
use App\Domain\BusinessPermits\BuildingPermits;
use App\Domain\BusinessPermits\BusinessPermitApplication;
use App\Domain\BusinessPermits\OfficeTaskAssignments;
use App\Domain\BusinessPermits\PermitDeclaration;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;
use Spatie\ResponseCache\Facades\ResponseCache;

final class BuildingPermitController
{
    public function show(Request $request): View
    {
        $building = $this->service($request);
        abort_unless($building->storefrontVisible(), 404);
        $revision = $building->selected();
        abort_unless($revision, 404);

        return view('business-permits.building-intake', ['documents' => $building::requiredDocuments($revision), 'revision' => $revision, 'service' => $building]);
    }

    public function submit(Request $request): RedirectResponse
    {
        $building = $this->service($request);
        abort_unless($building->storefrontVisible(), 404);
        $revision = $building->selected();
        abort_unless($revision, 404);
        $requirements = $building::requiredDocuments($revision);
        $fields = array_keys(PermitDeclaration::DETAILS);
        $input = $request->validate(array_fill_keys($fields, 'required|string|max:255')
            + array_fill_keys(array_keys($requirements), 'required|file|mimes:pdf|max:2048')
            + ['confirmed' => 'accepted', 'revision' => 'sometimes|integer|in:'.$revision->id]);
        $customer = auth('customer')->user();
        $documents = [];
        foreach ($requirements as $kind => $label) {
            $documents[$kind] = $input[$kind]->get();
        }
        $permit = $building->submit($customer->id, trim($customer->first_name.' '.$customer->last_name),
            array_intersect_key($input, array_flip($fields)), $documents, (int) $revision->id);

        return redirect()->route('business-permits.edit', $permit)->with('status', 'Your '.$building::NAME.' application was submitted for review.');
    }

    public function commission(Request $request): RedirectResponse
    {
        $building = $this->service($request);
        $input = $request->validate([
            'definition' => 'required|integer|min:1', 'fee_minor' => 'required|integer|min:1|max:99999999999',
            'confirmed' => 'accepted', 'documents' => 'sometimes|required|array',
            'documents.*' => 'required|string|distinct|in:'.implode(',', array_keys($building::DOCUMENTS)),
            'template' => 'nullable|integer|min:1',
            'storefront_label' => 'sometimes|required|string|max:80', 'visible' => 'sometimes|boolean',
        ]);
        $id = $building->commission((int) $input['definition'], (int) $input['fee_minor'], (int) auth('admin')->id(),
            $input['documents'] ?? $building::DEFAULT_DOCUMENTS, isset($input['template']) ? (int) $input['template'] : null,
            $input['storefront_label'] ?? null, isset($input['visible']) ? (bool) $input['visible'] : null);

        ResponseCache::forget(route('shop.home.index'));

        return redirect()->route('admin.permit-commissioning.guide')->with('status', $building::NAME." fee revision #{$id} selected.");
    }

    public function replace(Request $request, BusinessPermitApplication $businessPermit, BuildingDocumentCorrections $corrections): RedirectResponse
    {
        abort_unless((int) $businessPermit->customer_id === (int) auth('customer')->id(), 404);
        $input = $request->validate(['correction' => 'required|integer|min:1', 'replacement' => 'required|file|mimes:pdf|max:2048']);
        $corrections->replace($businessPermit->id, (int) auth('customer')->id(), (int) $input['correction'], $input['replacement']->get());

        return redirect()->route('business-permits.edit', $businessPermit)->with('status', 'Replacement document submitted for Engineering review.');
    }

    public function document(Request $request, BusinessPermitApplication $businessPermit, string $kind, BuildingPermits $building, OfficeTaskAssignments $assignments): Response
    {
        $building = BuildingPermits::forSku($businessPermit->fee_sku);
        abort_unless($building && isset($building::DOCUMENTS[$kind]), 404);
        $actor = (int) auth('admin')->id();
        $work = DB::table('permit_office_work as work')->join('permit_office_routings as routing', 'routing.id', '=', 'work.routing_id')
            ->where('routing.application_id', $businessPermit->id)->first(['work.*']);
        $reviewer = DB::table('business_permit_application_events')->where('application_id', $businessPermit->id)
            ->where('actor_type', 'admin')->where('to_status', 'under_review')->latest('id')->value('actor_id');
        abort_unless($actor === (int) $reviewer || ($work && $assignments->mayComplete($work, $actor)), 403);

        $version = $request->validate(['version' => ['sometimes', 'string', 'regex:/\A(?:original|[1-9][0-9]*)\z/']])['version'] ?? null;

        return response($building->document($businessPermit->id, $kind, $version), 200, [
            'Content-Type' => 'application/pdf', 'Content-Disposition' => 'attachment; filename="'.$kind.'.pdf"',
            'X-Content-Type-Options' => 'nosniff', 'Cache-Control' => 'private, no-store',
        ]);
    }

    private function service(Request $request): BuildingPermits
    {
        return BuildingPermits::forSlug((string) $request->route('permitService')) ?? abort(404);
    }
}
