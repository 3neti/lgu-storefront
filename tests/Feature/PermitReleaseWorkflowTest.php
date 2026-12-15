<?php

use App\Domain\BusinessPermits\AssessmentWorkflow;
use App\Domain\BusinessPermits\BusinessPermitApplication;
use App\Domain\BusinessPermits\PaymentWorkflow;
use App\Domain\BusinessPermits\PermitDocument;
use App\Domain\BusinessPermits\PermitIssuanceWorkflow;
use App\Domain\BusinessPermits\PermitReleaseWorkflow;
use App\Domain\BusinessPermits\TreasuryWorkflow;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;
use Webkul\Customer\Models\Customer;
use Webkul\User\Models\Admin;
use Webkul\User\Models\Role;

uses(TestCase::class);

function receiptBackedApplication(string $receiptNumber): array
{
    $customer = Customer::factory()->create();
    $preparer = Admin::factory()->create();
    $verifier = Admin::factory()->create();
    $approver = Admin::factory()->create();
    $application = BusinessPermitApplication::factory()->create(['customer_id' => $customer->id, 'status' => 'reviewed']);
    $assessments = app(AssessmentWorkflow::class);
    $assessmentId = $assessments->start($application->id, $preparer->id, $preparer->name);
    $assessments->addLine($assessmentId, ['description' => 'Fee', 'amount' => '300.30', 'source_reference' => 'Schedule'], $preparer->id, $preparer->name);
    $assessments->submit($assessmentId, $preparer->id, $preparer->name);
    $assessments->verify($assessmentId, $verifier->id, $verifier->name);
    $assessments->approve($assessmentId, $approver->id, $approver->name);
    $paymentId = app(PaymentWorkflow::class)->prepare($assessmentId, $preparer->id);
    DB::table('business_permit_payment_requests')->where('id', $paymentId)->update(['status' => 'provider_confirmed', 'attempt_reference' => 'attempt', 'provider_target_minor' => 30030, 'provider_collected_minor' => 30030, 'provider_checked_at' => now(), 'provider_confirmed_at' => now()]);
    $treasury = app(TreasuryWorkflow::class);
    $treasury->recordCollection($paymentId, $preparer->id, $preparer->name);
    if ($receiptNumber !== '') {
        $treasury->recordReceipt($paymentId, $receiptNumber, now()->toDateString(), $preparer->id, $preparer->name);
    }

    return [$customer, $preparer, $application, $paymentId];
}

function issueTestPermit(int $applicationId, string $number, Admin $staff): void
{
    app(PermitIssuanceWorkflow::class)->issue($applicationId, ['permit_number' => $number, 'issued_on' => now()->toDateString(), 'valid_from' => now()->toDateString(), 'valid_until' => now()->addYear()->toDateString(), 'municipality' => 'Test Municipality', 'signatory_name' => 'Test Mayor', 'signatory_title' => 'Mayor', 'heading' => 'Business Permit', 'statement' => 'Test statement', 'issue_confirmed' => true], $staff->id, $staff->name);
}

test('staff records authorization and actual release after an official receipt', function () {
    [$customer, $staff, $application] = receiptBackedApplication('0000123');
    $role = Role::factory()->create(['permission_type' => 'custom', 'permissions' => ['permit-release']]);
    $viewer = Admin::factory()->create(['role_id' => $role->id]);
    $this->actingAs($viewer, 'admin')->get(route('admin.permit-release.index'))->assertOk()->assertSee('0000123');
    $this->post(route('admin.permit-release.authorize', $application->id), ['authorization_reference' => 'AUTH-1', 'requirements_confirmed' => '1'])->assertStatus(401);
    $this->post(route('admin.permit-release.release', $application->id), ['permit_number' => 'BP-001', 'released_to' => 'Owner', 'handover_confirmed' => '1'])->assertStatus(401);
    $this->actingAs($staff, 'admin')->post(route('admin.permit-release.release', $application->id), ['permit_number' => 'BP-001', 'released_to' => 'Owner', 'handover_confirmed' => '1'])->assertSessionHasErrors('release');
    $this->post(route('admin.permit-release.authorize', $application->id), ['authorization_reference' => 'AUTH-1'])->assertSessionHasErrors('requirements_confirmed');
    $this->post(route('admin.permit-release.authorize', $application->id), ['authorization_reference' => 'AUTH-1', 'requirements_confirmed' => '1'])->assertRedirect();
    $this->post(route('admin.permit-release.authorize', $application->id), ['authorization_reference' => 'AUTH-1', 'requirements_confirmed' => '1'])->assertRedirect();
    $this->get(route('admin.permit-release.show', $application->id))->assertOk()->assertSee('AUTH-1')->assertSee('Issue permit PDF');
    $preview = $this->get(route('admin.permit-release.document', $application->id))->assertOk()->assertHeader('Content-Type', 'application/pdf');
    expect($preview->getContent())->toStartWith('%PDF-');
    $this->actingAs($customer, 'customer')->get(route('business-permits.document', $application))->assertNotFound();
    $this->actingAs($staff, 'admin');
    issueTestPermit($application->id, 'BP-001', $staff);
    $this->get(route('admin.permit-release.show', $application->id))->assertOk()->assertSee('Record release');
    $this->post(route('admin.permit-release.release', $application->id), ['permit_number' => 'BP-001', 'released_to' => 'Owner'])->assertSessionHasErrors('handover_confirmed');
    $release = ['permit_number' => 'BP-001', 'released_to' => 'Owner', 'handover_confirmed' => '1'];
    $this->post(route('admin.permit-release.release', $application->id), $release)->assertRedirect();
    $this->post(route('admin.permit-release.release', $application->id), $release)->assertRedirect();
    $this->get(route('admin.permit-release.show', $application->id))->assertOk()->assertSee('BP-001');
    expect(DB::table('business_permit_authorizations')->where('application_id', $application->id)->count())->toBe(1);
    $this->actingAs($customer, 'customer')->get(route('business-permits.edit', $application))->assertOk()->assertSee('BP-001');
    $pdf = $this->get(route('business-permits.document', $application))->assertOk()->assertHeader('Content-Type', 'application/pdf');
    expect($pdf->getContent())->toStartWith('%PDF-');
    $other = Customer::factory()->create();
    $this->actingAs($other, 'customer')->get(route('business-permits.edit', $application))->assertNotFound();
    $this->get(route('business-permits.document', $application))->assertNotFound();
});

test('receipt and unchanged evidence are required before authorization and release', function () {
    [$customer, $staff, $application, $paymentId] = receiptBackedApplication('');
    $workflow = app(PermitReleaseWorkflow::class);
    expect(fn () => $workflow->authorize($application->id, 'AUTH-1', true, $staff->id, $staff->name))->toThrow(ValidationException::class);
    app(TreasuryWorkflow::class)->recordReceipt($paymentId, '0000456', now()->toDateString(), $staff->id, $staff->name);
    $workflow->authorize($application->id, 'AUTH-1', true, $staff->id, $staff->name);
    DB::table('business_permit_applications')->where('id', $application->id)->update(['business_name' => 'Changed business']);
    expect(fn () => $workflow->release($application->id, 'BP-002', 'Owner', $staff->id, $staff->name))->toThrow(ValidationException::class);
    expect(fn () => app(PermitDocument::class)->render($application->id))->toThrow(ValidationException::class);
    expect(DB::table('business_permit_authorizations')->where('application_id', $application->id)->value('released_at'))->toBeNull();
});

test('a permit number cannot be reused or changed on a repeated release', function () {
    [$customer, $staff, $first] = receiptBackedApplication('0000789');
    [$other, $otherStaff, $second] = receiptBackedApplication('0000790');
    $workflow = app(PermitReleaseWorkflow::class);
    $workflow->authorize($first->id, 'AUTH-1', true, $staff->id, $staff->name);
    $workflow->authorize($second->id, 'AUTH-2', true, $staff->id, $staff->name);
    issueTestPermit($first->id, 'BP-003', $staff);
    issueTestPermit($second->id, 'BP-004', $staff);
    $workflow->release($first->id, 'BP-003', 'Owner', $staff->id, $staff->name);
    expect(fn () => $workflow->release($second->id, 'BP-003', 'Owner', $staff->id, $staff->name))->toThrow(ValidationException::class);
    expect(fn () => $workflow->release($first->id, 'BP-004', 'Owner', $staff->id, $staff->name))->toThrow(ValidationException::class);
});

test('issuance requires authorization, valid dates and an issuing permission', function () {
    [$customer, $staff, $application] = receiptBackedApplication('0000841');
    $input = ['permit_number' => 'BP-100', 'issued_on' => now()->toDateString(), 'valid_from' => now()->toDateString(), 'valid_until' => now()->subDay()->toDateString(), 'municipality' => 'Test Municipality', 'signatory_name' => 'Test Mayor', 'signatory_title' => 'Mayor', 'heading' => 'Business Permit', 'statement' => 'Test statement', 'issue_confirmed' => '1'];
    $workflow = app(PermitIssuanceWorkflow::class);
    expect(fn () => $workflow->issue($application->id, $input, $staff->id, $staff->name))->toThrow(ValidationException::class);
    $input['valid_until'] = now()->addYear()->toDateString();
    expect(fn () => $workflow->issue($application->id, $input, $staff->id, $staff->name))->toThrow(ValidationException::class);
    app(PermitReleaseWorkflow::class)->authorize($application->id, 'AUTH-100', true, $staff->id, $staff->name);
    $role = Role::factory()->create(['permission_type' => 'custom', 'permissions' => ['permit-release']]);
    $viewer = Admin::factory()->create(['role_id' => $role->id]);
    $this->actingAs($viewer, 'admin')->post(route('admin.permit-release.issue', $application->id), $input)->assertStatus(401);
    $this->actingAs($staff, 'admin')->post(route('admin.permit-release.issue', $application->id), $input)->assertRedirect();
    $this->post(route('admin.permit-release.issue', $application->id), $input)->assertSessionHasErrors('issuance');
    $authorizationId = DB::table('business_permit_authorizations')->where('application_id', $application->id)->value('id');
    $issuance = DB::table('business_permit_issuances')->where('authorization_id', $authorizationId)->sole();
    expect($issuance->signatory_name)->toBe('Test Mayor')->and($issuance->valid_until)->toBe($input['valid_until']);
    expect(json_decode($issuance->template_snapshot, true)['municipality'])->toBe('Test Municipality');
    expect(json_decode($issuance->template_snapshot, true)['version'])->toBe('municipal-permit-v2');
});

test('released PDF is the frozen issued artifact and detects tampering', function () {
    [$customer, $staff, $application] = receiptBackedApplication('0000842');
    $workflow = app(PermitReleaseWorkflow::class);
    $workflow->authorize($application->id, 'AUTH-101', true, $staff->id, $staff->name);
    issueTestPermit($application->id, 'BP-101', $staff);
    $document = app(PermitDocument::class);
    $issued = $document->render($application->id);
    $workflow->release($application->id, 'BP-101', 'Owner', $staff->id, $staff->name);
    expect($document->render($application->id, true))->toBe($issued);
    $authorizationId = DB::table('business_permit_authorizations')->where('application_id', $application->id)->value('id');
    DB::table('business_permit_issuances')->where('authorization_id', $authorizationId)->update(['pdf_base64' => base64_encode('%PDF-altered')]);
    expect(fn () => $document->render($application->id, true))->toThrow(ValidationException::class);
});

test('a damaged issued PDF cannot be released', function () {
    [$customer, $staff, $application] = receiptBackedApplication('0000843');
    $workflow = app(PermitReleaseWorkflow::class);
    $workflow->authorize($application->id, 'AUTH-102', true, $staff->id, $staff->name);
    issueTestPermit($application->id, 'BP-102', $staff);
    $authorizationId = DB::table('business_permit_authorizations')->where('application_id', $application->id)->value('id');
    DB::table('business_permit_issuances')->where('authorization_id', $authorizationId)->update(['pdf_base64' => base64_encode('%PDF-altered')]);
    expect(fn () => $workflow->release($application->id, 'BP-102', 'Owner', $staff->id, $staff->name))->toThrow(ValidationException::class);
    expect(DB::table('business_permit_authorizations')->where('id', $authorizationId)->value('released_at'))->toBeNull();
});

test('public verification is available only after release and reveals limited facts', function () {
    [$customer, $staff, $application] = receiptBackedApplication('0000844');
    $workflow = app(PermitReleaseWorkflow::class);
    $workflow->authorize($application->id, 'AUTH-103', true, $staff->id, $staff->name);
    issueTestPermit($application->id, 'BP-103', $staff);
    $authorizationId = DB::table('business_permit_authorizations')->where('application_id', $application->id)->value('id');
    $issuance = DB::table('business_permit_issuances')->where('authorization_id', $authorizationId)->sole();
    $url = route('permits.verify', $issuance->verification_reference);
    $this->get($url)->assertNotFound();
    $workflow->release($application->id, 'BP-103', 'Owner', $staff->id, $staff->name);
    $this->get($url)->assertOk()->assertSee('BP-103')->assertSee($application->business_name)->assertSee('Within recorded dates')
        ->assertDontSee($application->owner_name)->assertDontSee($application->business_address)->assertDontSee('0000844')->assertDontSee('AUTH-103');
    $this->get(route('permits.verify', str_repeat('0', 32)))->assertNotFound();
    $this->travel(-1)->days();
    $this->get($url)->assertOk()->assertSee('Validity has not started');
    $this->travelBack();
    $this->travel(2)->years();
    $this->get($url)->assertOk()->assertSee('Recorded validity has ended');
    $this->travelBack();
    DB::table('business_permit_issuances')->where('id', $issuance->id)->update(['municipality' => 'Changed']);
    $this->get($url)->assertNotFound();
});

test('public verification refuses changed evidence and damaged permit documents', function () {
    [$customer, $staff, $application] = receiptBackedApplication('0000845');
    $workflow = app(PermitReleaseWorkflow::class);
    $workflow->authorize($application->id, 'AUTH-104', true, $staff->id, $staff->name);
    issueTestPermit($application->id, 'BP-104', $staff);
    $workflow->release($application->id, 'BP-104', 'Owner', $staff->id, $staff->name);
    $authorizationId = DB::table('business_permit_authorizations')->where('application_id', $application->id)->value('id');
    $issuance = DB::table('business_permit_issuances')->where('authorization_id', $authorizationId)->sole();
    $url = route('permits.verify', $issuance->verification_reference);
    DB::table('business_permit_issuances')->where('id', $issuance->id)->update(['pdf_base64' => base64_encode('%PDF-altered')]);
    $this->get($url)->assertNotFound();
    DB::table('business_permit_issuances')->where('id', $issuance->id)->update(['pdf_base64' => $issuance->pdf_base64]);
    DB::table('business_permit_applications')->where('id', $application->id)->update(['business_name' => 'Changed']);
    $this->get($url)->assertNotFound();
});

test('Admin reviews and selects versioned artwork for issuance while stored permits retain their bytes', function () {
    [$customer, $staff, $application] = receiptBackedApplication('0000891');
    $workflow = app(PermitReleaseWorkflow::class);
    $workflow->authorize($application->id, 'AUTH-PDF-MERGE', true, $staff->id, $staff->name);
    $routes = 'admin.permit-commissioning.templates.';
    $role = Role::factory()->create(['permission_type' => 'custom', 'permissions' => ['permit-commissioning']]);
    $commissioner = Admin::factory()->create(['role_id' => $role->id, 'status' => true]);
    $reviewerRole = Role::factory()->create(['permission_type' => 'custom', 'permissions' => ['business-permits']]);
    $reviewer = Admin::factory()->create(['role_id' => $reviewerRole->id, 'status' => true]);
    $upload = function (string $name) {
        $bytes = \Barryvdh\DomPDF\Facade\Pdf::loadHTML('<h1>'.e($name).'</h1>')->setPaper('a4')->output();

        return ['name' => $name, 'background' => \Illuminate\Http\UploadedFile::fake()->createWithContent('artwork.pdf', $bytes)];
    };

    $this->actingAs($reviewer, 'admin')->get(route($routes.'index'))->assertStatus(401);
    $this->actingAs($commissioner, 'admin')->get(route($routes.'index'))->assertOk()->assertSee('Upload a draft');
    $this->post(route($routes.'store'), $upload('First artwork'))->assertRedirect(route($routes.'index'));
    $first = DB::table('permit_pdf_templates')->where('name', 'First artwork')->first();
    $this->post(route($routes.'select', $first->id))->assertSessionHasErrors('template');
    $this->post(route($routes.'publish', $first->id), ['reviewed' => 1])->assertSessionHasErrors('publish');
    $preview = $this->get(route($routes.'preview', $first->id))->assertOk()->assertHeader('Content-Type', 'application/pdf');
    expect($preview->getContent())->toStartWith('%PDF-');
    $this->post(route($routes.'publish', $first->id), ['reviewed' => 1])->assertRedirect(route($routes.'index'));
    expect(app(\App\Domain\BusinessPermits\PermitPdfTemplates::class)->active())->toBeNull();
    $this->post(route($routes.'select', $first->id))->assertRedirect(route($routes.'index'));

    issueTestPermit($application->id, 'BP-PDF-MERGE', $staff);
    $issued = DB::table('business_permit_issuances')->where('permit_number', 'BP-PDF-MERGE')->first();
    $snapshot = json_decode($issued->template_snapshot, true, flags: JSON_THROW_ON_ERROR);
    expect($snapshot)->toMatchArray([
        'version' => 'merged-permit-v1', 'admin_version_id' => $first->id,
        'background_hash' => $first->background_hash, 'field_map_hash' => $first->field_map_hash,
    ]);
    $original = app(PermitDocument::class)->render($application->id);
    expect(hash('sha256', $original))->toBe($issued->pdf_hash);

    $this->post(route($routes.'store'), $upload('Replacement artwork'))->assertRedirect(route($routes.'index'));
    $second = DB::table('permit_pdf_templates')->where('name', 'Replacement artwork')->first();
    $this->get(route($routes.'preview', $second->id))->assertOk();
    $this->post(route($routes.'publish', $second->id), ['reviewed' => 1])->assertRedirect(route($routes.'index'));
    $this->post(route($routes.'select', $second->id))->assertRedirect(route($routes.'index'));
    expect(app(PermitDocument::class)->render($application->id))->toBe($original);
});

test('commissioning staff can mail merge JSON into the Ipil specimen without issuing a permit', function () {
    $route = route('admin.permit-commissioning.templates.ipil-merge');
    $role = Role::factory()->create(['permission_type' => 'custom', 'permissions' => ['permit-commissioning']]);
    $admin = Admin::factory()->create(['role_id' => $role->id, 'status' => true]);
    $reviewerRole = Role::factory()->create(['permission_type' => 'custom', 'permissions' => ['business-permits']]);
    $reviewer = Admin::factory()->create(['role_id' => $reviewerRole->id, 'status' => true]);
    $facts = app(\App\Domain\BusinessPermits\IpilPermitMailMerge::class)->sample();
    $facts['business_name'] = 'Mail Merge Market';
    $before = DB::table('business_permit_issuances')->count();

    $this->actingAs($reviewer, 'admin')->post($route, [])->assertStatus(401);
    $this->actingAs($admin, 'admin')->get(route('admin.permit-commissioning.templates.index'))
        ->assertOk()->assertSee('Manual mail merge')->assertSee('Fresh Fish Retailer')->assertSee('OR-SAMPLE-0003')
        ->assertSee('ipil-template-thumbnail.png')->assertSee('Open blank template PDF')
        ->assertSee('Replace template image')->assertSee('Replace signature image')
        ->assertSee('View field map')->assertSee('Lines or height')->assertSee('Verification QR')->assertSee('Sample signature')->assertSee('Save layout as draft');
    $this->get(route('admin.permit-commissioning.templates.ipil-artwork'))->assertOk()
        ->assertHeader('Content-Type', 'application/pdf');
    $this->post($route, ['merge_data' => '{'])->assertSessionHasErrors('merge_data');
    $this->post($route, ['merge_data' => json_encode(array_replace($facts, ['lines_of_business' => 'Fish']))])
        ->assertSessionHasErrors('merge_data');
    $duplicated = $facts;
    $duplicated['official_receipts'][1]['number'] = $duplicated['official_receipts'][0]['number'];
    $this->post($route, ['merge_data' => json_encode($duplicated)])->assertSessionHasErrors('merge_data');

    $single = $facts;
    unset($single['official_receipts']);
    $single['receipt_number'] = 'OR-LEGACY-SINGLE';
    $this->post($route, ['merge_data' => json_encode($single)])->assertOk();

    $response = $this->post($route, ['merge_data' => json_encode($facts)])->assertOk()
        ->assertHeader('Content-Type', 'application/pdf')
        ->assertHeader('Content-Disposition', 'inline; filename="ipil-mail-merge-specimen.pdf"');

    expect($response->getContent())->toStartWith('%PDF-')
        ->and(DB::table('business_permit_issuances')->count())->toBe($before);
    $default = app(\App\Domain\BusinessPermits\IpilPermitMailMerge::class)->fieldMap();
    $placement = array_map(fn (array $slot) => array_slice($slot, 1), $default['fields']);
    $placement['qr'] = $default['qr'];
    $placement['signature'] = [100, 199, 48, 12];
    $placement['business_name'][0] = 20;
    $moved = $this->post($route, ['merge_data' => json_encode($facts), 'placement' => $placement])->assertOk();
    $upload = \Illuminate\Http\UploadedFile::fake();
    $this->post($route, [
        'merge_data' => json_encode($facts), 'placement' => $placement,
        'template_image' => $upload->image('artwork.jpg', 420, 594),
        'signature_image' => $upload->image('signature.png', 260, 60),
    ])->assertOk()->assertHeader('Content-Type', 'application/pdf');
    $this->post($route, [
        'merge_data' => json_encode($facts),
        'signature_image' => $upload->createWithContent('signature.svg', '<svg/>'),
    ])->assertSessionHasErrors('signature_image');

    expect($moved->getContent())->not->toBe($response->getContent());
    $invalid = array_replace($placement, ['signature' => [200, 199, 48, 12]]);
    $this->post($route, ['merge_data' => json_encode($facts), 'placement' => $invalid])
        ->assertSessionHasErrors('placement');

    $this->post(route('admin.permit-commissioning.templates.ipil-draft'), [
        'draft_name' => 'Moved Ipil layout', 'placement' => $placement,
        'template_image' => $upload->image('replacement.png', 420, 594),
    ])->assertRedirect(route('admin.permit-commissioning.templates.index'));
    $draft = DB::table('permit_pdf_templates')->where('name', 'Moved Ipil layout')->first();
    $map = json_decode($draft->field_map, true, flags: JSON_THROW_ON_ERROR);
    expect($map['signature'])->toBe($placement['signature'])
        ->and($draft->published_at)->toBeNull()
        ->and($draft->background_hash)->not->toBe(hash('sha256', app(\App\Domain\BusinessPermits\IpilPermitMailMerge::class)->artwork()));
    $this->get(route('admin.permit-commissioning.templates.preview', $draft->id))->assertOk();
    $this->post(route('admin.permit-commissioning.templates.publish', $draft->id), ['reviewed' => 1])
        ->assertRedirect(route('admin.permit-commissioning.templates.index'));
});
