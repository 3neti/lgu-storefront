<?php

use App\Domain\BusinessPermits\ApplicationStatus;
use App\Domain\BusinessPermits\ApplicationWorkflow;
use App\Domain\BusinessPermits\AssessmentWorkflow;
use App\Domain\BusinessPermits\BusinessPermitApplication;
use App\Domain\BusinessPermits\LocalPermitSimulation;
use App\Domain\BusinessPermits\PaymentWorkflow;
use App\Domain\BusinessPermits\PermitDeclaration;
use App\Domain\BusinessPermits\PermitIssuanceWorkflow;
use App\Domain\BusinessPermits\PermitOrderWorkflow;
use App\Domain\BusinessPermits\PermitReleaseWorkflow;
use App\Domain\BusinessPermits\PermitRenewals;
use App\Domain\BusinessPermits\PermitRulePin;
use App\Domain\BusinessPermits\PilotActivation;
use App\Domain\BusinessPermits\PublicPermitVerification;
use App\Domain\BusinessPermits\ReceiptDocument;
use App\Domain\BusinessPermits\TreasuryWorkflow;
use App\Domain\BusinessPermits\WorkflowDefinitionRepository;
use App\Domain\BusinessPermits\XChangePartnerClient;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;
use Webkul\Customer\Models\Customer;
use Webkul\Product\Models\Product;
use Webkul\User\Models\Admin;

uses(TestCase::class);

test('an issued Fresh Fish Retailer permit carries forward into a signed renewal approved for 14535 pesos', function () {
    $customer = Customer::factory()->create();
    [$preparer, $verifier, $approver] = Admin::factory()->count(3)->create(['status' => true])->all();
    $sku = 'MAYOR-FRESH-FISH-RETAILER';
    $original = BusinessPermitApplication::factory()->create([
        'customer_id' => $customer->id, 'status' => 'reviewed', 'fee_sku' => $sku, 'fee_name' => 'Fresh Fish Retailer',
    ]);
    $assessments = app(AssessmentWorkflow::class);
    $sourceAssessmentId = $assessments->start($original->id, $preparer->id, $preparer->name);
    $assessments->addLine($sourceAssessmentId, ['description' => 'Original fee', 'amount' => '5.00', 'source_reference' => 'Source permit'], $preparer->id, $preparer->name);
    $assessments->submit($sourceAssessmentId, $preparer->id, $preparer->name);
    $assessments->verify($sourceAssessmentId, $verifier->id, $verifier->name);
    $assessments->approve($sourceAssessmentId, $approver->id, $approver->name);
    $sourceHash = DB::table('business_permit_assessments')->find($sourceAssessmentId)->approved_hash;
    $paymentId = app(PaymentWorkflow::class)->prepare($sourceAssessmentId, $preparer->id);
    DB::table('business_permit_payment_requests')->where('id', $paymentId)->update([
        'status' => 'provider_confirmed', 'attempt_reference' => 'renewal-source',
        'provider_target_minor' => 500, 'provider_collected_minor' => 500,
        'provider_checked_at' => now(), 'provider_confirmed_at' => now(),
    ]);
    $treasury = app(TreasuryWorkflow::class);
    $treasury->recordCollection($paymentId, $preparer->id, $preparer->name);
    $treasury->recordReceipt($paymentId, 'RENEW-SOURCE-OR', now()->toDateString(), $preparer->id, $preparer->name);
    $release = app(PermitReleaseWorkflow::class);
    $release->authorize($original->id, 'RENEW-SOURCE-AUTH', true, $preparer->id, $preparer->name);
    $number = 'RENEW-SOURCE-PERMIT';
    app(PermitIssuanceWorkflow::class)->issue($original->id, [
        'permit_number' => $number, 'issued_on' => now()->toDateString(), 'valid_from' => now()->toDateString(),
        'valid_until' => now()->addYear()->toDateString(), 'municipality' => 'Test Municipality',
        'signatory_name' => 'Test Mayor', 'signatory_title' => 'Mayor', 'heading' => 'Business Permit',
        'statement' => 'Test statement', 'issue_confirmed' => true,
    ], $preparer->id, $preparer->name);

    $definitions = app(WorkflowDefinitionRepository::class);
    $definitionId = $definitions->storeDraft('renewal-test', file_get_contents(app_path('Domain/BusinessPermits/Definitions/staff-permit.v1.yaml')), $preparer->id);
    $definitions->publish($definitionId, $preparer->id);
    $this->artisan('permits:publish-development-renewal', ['definition' => $definitionId, 'actor' => $preparer->id])->assertSuccessful();
    $revisionId = DB::table('permit_rule_revisions')->where('municipality_key', 'renewal-test')->sole()->id;
    expect(fn () => app(PilotActivation::class)->review($revisionId, null))->toThrow(ValidationException::class, 'cannot activate checkout');
    config(['permit-workflow.renewal_revision_id' => $revisionId]);

    $url = route('business-permits.renew', $original);
    $this->actingAs($customer, 'customer')->post($url)->assertNotFound();
    $release->release($original->id, $number, $original->owner_name, $preparer->id, $preparer->name);
    $issued = DB::table('business_permit_issuances')->where('permit_number', $number)->first();

    $this->actingAs(Customer::factory()->create(), 'customer')->post($url)->assertNotFound();
    $this->actingAs($customer, 'customer')->get(route('business-permits.edit', $original))->assertOk()->assertSee('Renew this permit');
    $this->post($url)->assertRedirect();
    $draft = BusinessPermitApplication::where('renews_issuance_id', $issued->id)->sole();
    $edit = route('business-permits.edit', $draft);
    $this->post($url)->assertRedirect($edit);
    expect($draft->only(array_keys(PermitDeclaration::DETAILS)))
        ->toBe($original->only(array_keys(PermitDeclaration::DETAILS)))
        ->and($draft->classification_selection)->toBe([$sku => 'Fresh Fish Retailer']);

    $review = route('business-permits.review', $draft);
    $submit = route('business-permits.submit', $draft);
    $this->get($review)->assertRedirect($edit)->assertSessionHasErrors('renewal_receipts_minor');
    $this->put(route('business-permits.update', $draft), [
        'renewal_receipts_year' => now()->subYear()->year, 'renewal_receipts' => '1300000.00',
    ])->assertRedirect($edit);
    $page = $this->get($review)->assertOk()->assertSee('Application for Business Permit Renewal')
        ->assertSee($number)->assertSee('Fresh Fish Retailer')->assertSee('1,300,000.00');
    $this->post($submit, ['undertaking' => '1', 'review_token' => $page->viewData('reviewToken')])
        ->assertSessionHasErrors('signature');
    $canvas = imagecreatetruecolor(600, 200);
    imagefill($canvas, 0, 0, imagecolorallocate($canvas, 255, 255, 255));
    imageline($canvas, 20, 100, 130, 50, imagecolorallocate($canvas, 0, 0, 0));
    ob_start();
    imagepng($canvas);
    $signature = 'data:image/png;base64,'.base64_encode(ob_get_clean());
    $this->put(route('business-permits.update', $draft), ['renewal_receipts' => '1300000.01'])->assertRedirect($edit);
    $this->post($submit, ['undertaking' => '1', 'review_token' => $page->viewData('reviewToken'), 'signature' => $signature])
        ->assertSessionHasErrors('signature');
    $this->assertDatabaseMissing('permit_declarations', ['application_id' => $draft->id]);
    $this->put(route('business-permits.update', $draft), ['renewal_receipts' => '1300000.00'])->assertRedirect($edit);
    $page = $this->get($review)->assertOk();
    $this->post($submit, ['undertaking' => '1', 'review_token' => $page->viewData('reviewToken'), 'signature' => $signature])
        ->assertRedirect($edit)->assertSessionHasNoErrors();

    $signed = DB::table('permit_declarations')->where('application_id', $draft->id)->sole();
    $declaration = json_decode($signed->declaration, true, flags: JSON_THROW_ON_ERROR);
    expect($declaration['renewal'])->toBe([
        'issuance_id' => (int) $issued->id, 'permit_number' => $number,
        'receipts_year' => now()->subYear()->year, 'declared_receipts_minor' => 130_000_000,
    ]);
    expect((int) DB::table('permit_workflow_runs')->where('application_id', $draft->id)->value('definition_id'))->toBe($definitionId);
    config(['permit-workflow.renewal_revision_id' => null]);

    $workflow = app(ApplicationWorkflow::class);
    $workflow->review($draft->id, ApplicationStatus::UnderReview, $preparer->id, $preparer->name, null);
    $workflow->review($draft->id, ApplicationStatus::Reviewed, $preparer->id, $preparer->name, null);
    $assessmentId = $assessments->start($draft->id, $preparer->id, $preparer->name);
    DB::beginTransaction();
    try {
        $assessments->addLine($assessmentId, ['description' => 'Unscheduled fee', 'amount' => '1.00', 'source_reference' => 'Unscheduled'], $preparer->id, $preparer->name);
        expect(fn () => $assessments->submit($assessmentId, $preparer->id, $preparer->name))
            ->toThrow(ValidationException::class, 'must match the pinned business fee lines');
    } finally {
        DB::rollBack();
    }
    $assessments->submit($assessmentId, $preparer->id, $preparer->name);
    $assessments->verify($assessmentId, $verifier->id, $verifier->name);
    $assessments->approve($assessmentId, $approver->id, $approver->name);
    $approved = DB::table('business_permit_assessments')->find($assessmentId);
    $assessments->assertApprovedSnapshot($approved);
    $snapshot = json_decode($approved->snapshot_data, true, flags: JSON_THROW_ON_ERROR);
    expect($approved->submitted_total)->toBe('14535.00')
        ->and($snapshot['renewal']['revision_id'])->toEqual($revisionId)
        ->and($snapshot['renewal']['declaration_fingerprint'])->toBe($signed->fingerprint)
        ->and($snapshot['renewal']['calculation']['total_minor'])->toBe(1_453_500)
        ->and(array_column($snapshot['lines'], 'amount', 'source_reference'))->toBe([
            'Renewal fee / business-tax' => '10710.00', 'Renewal fee / health' => '100.00',
            'Renewal fee / laminated-id' => '25.00', 'Renewal fee / mayors-permit' => '1000.00',
            'Renewal fee / occupation' => '100.00', 'Renewal fee / solid-waste' => '2500.00',
            'Renewal fee / weights-and-measures' => '100.00',
        ]);
    $this->get($edit)->assertOk()->assertSee('Approved total ₱14,535.00');
    expect(fn () => app(PaymentWorkflow::class)->prepare($assessmentId, $preparer->id))->toThrow(ValidationException::class, 'Online payment is unavailable')
        ->and(DB::table('business_permit_assessments')->find($sourceAssessmentId)->approved_hash)->toBe($sourceHash)
        ->and(DB::table('business_permit_issuances')->find($issued->id)->pdf_hash)->toBe($issued->pdf_hash)
        ->and(app(PilotActivation::class)->current())->toBeNull();

    $checkout = app(PermitOrderWorkflow::class);
    $pin = app(PermitRulePin::class)->find($draft->id);
    foreach ($checkout->assessmentFees($pin) as $line) {
        Product::factory()->virtual()->create(['sku' => $line['product_sku']]);
    }

    config([
        'app.url' => 'http://lgu.test',
        'permit-workflow.simulation.enabled' => true,
        'permit-workflow.simulation.renewal_assessment_id' => $assessmentId,
    ]);
    $this->app->instance(XChangePartnerClient::class, new LocalPermitSimulation);
    $payments = app(PaymentWorkflow::class);
    expect(fn () => $payments->prepare($assessmentId, $preparer->id))->toThrow(ValidationException::class, 'Online payment is unavailable');

    $this->app->instance('env', 'local');
    try {
        $renewalPayment = $payments->prepare($assessmentId, $preparer->id);
        expect($payments->prepare($assessmentId, $preparer->id))->toBe($renewalPayment);
        $order = $checkout->existing($assessmentId, $approved->approved_hash);
        expect($order->invoices()->count())->toBe(0);
        $payments->initiate($renewalPayment, $customer->id);
        config(['permit-workflow.simulation.renewal_assessment_id' => null]);
        expect(fn () => $payments->check($renewalPayment, $customer->id))->toThrow(ValidationException::class, 'Online payment is unavailable');
        config(['permit-workflow.simulation.renewal_assessment_id' => $assessmentId]);
        $returnForCorrection = fn () => $workflow->requestRenewalCorrection($assessmentId, $preparer->id, $preparer->name, 'Correct receipts.');
        expect($returnForCorrection)->toThrow(ValidationException::class, 'Treasury must reconcile');

        DB::beginTransaction();
        try {
            config(['permit-workflow.simulation.renewal_inquiry' => 'pending']);
            $this->app->instance('env', 'testing');
            $this->app->instance(XChangePartnerClient::class, new class extends LocalPermitSimulation
            {
                protected function renewalEnvironmentEnabled(): bool
                {
                    return app()->environment('testing');
                }
            });
            $theme = themes()->current()->code;
            $this->actingAs($preparer, 'admin');
            $reconciliation = route('admin.permit-treasury.renewal-payment.reconcile', $renewalPayment);
            $treasuryPayment = route('admin.permit-treasury.show', $renewalPayment);
            $this->post($reconciliation)->assertRedirect($treasuryPayment)->assertSessionHasNoErrors();
            $this->post($reconciliation)->assertRedirect($treasuryPayment)->assertSessionHasNoErrors();
            if (! themes()->exists('municipal')) {
                themes()->loadThemes();
            }
            themes()->set('municipal');
            $this->get($treasuryPayment)->assertOk()->assertSee('Replacement checkout stays blocked');
            themes()->set($theme);
            $this->actingAs($customer, 'customer')->get(route('business-permits.payment.show', $renewalPayment))
                ->assertOk()->assertSee('Treasury is reconciling')->assertDontSee('QR Ph payment instructions');
            $this->app->instance('env', 'local');
            $pending = DB::table('business_permit_payment_requests')->find($renewalPayment);
            expect($pending->status)->toBe('awaiting_payment')->and($pending->qr_image)->toBeNull()
                ->and($pending->renewal_correction_started_at)->not->toBeNull()
                ->and($payments->prepare($assessmentId, $preparer->id))->toBe($renewalPayment)
                ->and($order->invoices()->count())->toBe(0)
                ->and($returnForCorrection)->toThrow(ValidationException::class, 'Treasury must reconcile');
            expect(DB::table('business_permit_payment_events')->where('payment_id', $renewalPayment)
                ->where('action', 'renewal_correction_check_started')->count())->toBe(1);

            $uncertain = new PaymentWorkflow($assessments, new class extends LocalPermitSimulation
            {
                public function inquiry(object $payment, string $code): array
                {
                    return [
                        'target_amount_minor' => (int) $payment->amount_minor, 'collected_total_minor' => 0,
                        'is_fully_collected' => false, 'is_terminal' => true,
                    ];
                }
            });
            $uncertain->reconcileRenewalCorrection($renewalPayment, $preparer->id);
            expect(DB::table('business_permit_payment_requests')->find($renewalPayment)->status)->toBe('review_required')
                ->and($returnForCorrection)->toThrow(ValidationException::class, 'Treasury must reconcile');

            config(['permit-workflow.simulation.renewal_inquiry' => 'final_unpaid']);
            $payments->reconcileRenewalCorrection($renewalPayment, $preparer->id);
            $payments->reconcileRenewalCorrection($renewalPayment, $preparer->id);
            expect(DB::table('business_permit_payment_requests')->find($renewalPayment)->status)->toBe('closed_unpaid')
                ->and(DB::table('business_permit_payment_events')->where('payment_id', $renewalPayment)
                    ->where('action', 'provider_closed_unpaid')->count())->toBe(1);

            $returnForCorrection();
            expect($order->fresh()->status)->toBe('canceled')
                ->and($order->invoices()->count())->toBe(0)
                ->and(DB::table('business_permit_payment_requests')->find($renewalPayment)->status)->toBe('superseded')
                ->and(fn () => $payments->initiate($renewalPayment, $customer->id))
                ->toThrow(HttpException::class, 'This payment request was replaced');
            $workflow->saveDraft($draft->id, $customer->id, ['renewal_receipts' => '1400000.00']);
            $signedRenewal = app(PermitDeclaration::class);
            $correctedDeclaration = $signedRenewal->prepare($draft->fresh(), []);
            $signedRenewal->record($correctedDeclaration, [
                'review_token' => $signedRenewal->reviewToken($correctedDeclaration), 'signature' => $signature, 'undertaking' => '1',
            ]);
            app(PermitRenewals::class)->pin($draft->fresh(), $correctedDeclaration);
            $workflow->submit($draft->id, $customer->id, $customer->first_name);
            $workflow->review($draft->id, ApplicationStatus::UnderReview, $preparer->id, $preparer->name, null);
            $workflow->review($draft->id, ApplicationStatus::Reviewed, $preparer->id, $preparer->name, null);
            $revisedId = $assessments->start($draft->id, $preparer->id, $preparer->name);
            $assessments->submit($revisedId, $preparer->id, $preparer->name);
            $assessments->verify($revisedId, $verifier->id, $verifier->name);
            $assessments->approve($revisedId, $approver->id, $approver->name);
            config([
                'permit-workflow.simulation.renewal_assessment_id' => $revisedId,
                'permit-workflow.simulation.renewal_inquiry' => 'confirmed',
            ]);
            $replacement = $payments->prepare($revisedId, $preparer->id);
            expect($replacement)->not->toBe($renewalPayment)
                ->and($payments->prepare($revisedId, $preparer->id))->toBe($replacement)
                ->and((int) DB::table('business_permit_payment_requests')->find($replacement)->amount_minor)->toBe(1_516_500);
        } finally {
            DB::rollBack();
            $this->app->instance('env', 'local');
            $this->app->instance(XChangePartnerClient::class, new LocalPermitSimulation);
            config([
                'permit-workflow.simulation.renewal_assessment_id' => $assessmentId,
                'permit-workflow.simulation.renewal_inquiry' => 'confirmed',
            ]);
        }

        $payments->reconcileRenewalCorrection($renewalPayment, $preparer->id);
        $payments->reconcileRenewalCorrection($renewalPayment, $preparer->id);
        expect($returnForCorrection)->toThrow(ValidationException::class, 'Treasury must reconcile')
            ->and(DB::table('business_permit_payment_events')->where('payment_id', $renewalPayment)
                ->where('action', 'provider_confirmed')->count())->toBe(1);
        $confirmed = DB::table('business_permit_payment_requests')->find($renewalPayment);
        expect($confirmed->attempt_reference)->toBe('SIM-RENEWAL-'.$renewalPayment)
            ->and($confirmed->status)->toBe('provider_confirmed')
            ->and((int) $confirmed->provider_collected_minor)->toBe(1_453_500)
            ->and($order->items)->toHaveCount(7)
            ->and((float) $order->grand_total)->toBe(14_535.0);

        $invoice = $order->invoices()->sole();
        expect($invoice->state)->toBe('paid')
            ->and((float) $invoice->grand_total)->toBe(14_535.0)
            ->and($invoice->items)->toHaveCount(7);
        foreach ($snapshot['lines'] as $line) {
            $item = $order->items->sole(fn ($item) => (string) $item->additional['permit_assessment_line_id'] === $line['id']);
            $invoiceItem = $invoice->items->sole('order_item_id', $item->id);
            expect($item->name)->toBe($line['description'])
                ->and((float) $item->total)->toBe((float) $line['amount'])
                ->and($invoiceItem->name)->toBe($line['description'])
                ->and((float) $invoiceItem->total)->toBe((float) $line['amount']);
        }
        $treasury->recordCollection($renewalPayment, $preparer->id, $preparer->name);
        $receipt = $treasury->recordReceipt($renewalPayment, 'TEST-RENEWAL-OR', now()->toDateString(), $preparer->id, $preparer->name);
        expect((int) DB::table('business_permit_receipts')->find($receipt)->amount_minor)->toBe(1_453_500)
            ->and(app(ReceiptDocument::class)->render($draft->id))->toStartWith('%PDF-')
            ->and(app(PilotActivation::class)->current())->toBeNull();

        $this->app->instance('env', 'testing');
        $this->app->instance(XChangePartnerClient::class, new class extends LocalPermitSimulation
        {
            public function enabled(): bool
            {
                return app()->environment('testing');
            }
        });
        $storefrontTheme = themes()->current()->code;
        $originalReceipt = DB::table('business_permit_receipts')->find($receipt);
        $originalCollection = DB::table('business_permit_collections')->where('payment_id', $renewalPayment)->sole();
        $originalInvoice = $invoice->getAttributes();
        $treasuryPage = route('admin.permit-treasury.show', $renewalPayment);
        $generate = route('admin.permit-treasury.renewal-supplement.qr', $renewalPayment);
        $reconcile = route('admin.permit-treasury.renewal-supplement.reconcile', $renewalPayment);
        $this->actingAs($preparer, 'admin');
        foreach (['1400000.00' => 63_000, '1200000.00' => -63_000] as $gross => $delta) {
            DB::beginTransaction();
            try {
                $this->post(route('admin.permit-treasury.renewal-correction', $renewalPayment), [
                    'activity' => $sku, 'gross_receipts' => $gross, 'reason' => 'Corrected gross receipts from Treasury review.',
                ])->assertRedirect($treasuryPage)->assertSessionHasNoErrors();
                if (! themes()->exists('municipal')) {
                    themes()->loadThemes();
                }
                themes()->set('municipal');
                $adjustment = DB::table('permit_renewal_treasury_adjustments')->where('payment_id', $renewalPayment)->sole();
                expect((int) $adjustment->delta_minor)->toBe($delta)
                    ->and((int) $adjustment->revised_minor)->toBe(1_453_500 + $delta)
                    ->and((int) $adjustment->revision_id)->toBe($revisionId);
                $authorize = fn () => $release->authorize($draft->id, 'TEST-BLOCKED-AUTH', true, $approver->id, $approver->name);
                expect($authorize)->toThrow(ValidationException::class, 'Permit release is on hold');

                if ($delta > 0) {
                    $this->post($generate)->assertRedirect($treasuryPage)->assertSessionHasNoErrors();
                    $this->post($generate)->assertRedirect($treasuryPage)->assertSessionHasNoErrors();
                    $this->get($treasuryPage)->assertOk()->assertSee('Simulated supplemental QR Ph')->assertSee('₱630.00');
                    $this->post($reconcile)->assertRedirect($treasuryPage)->assertSessionHasNoErrors();
                    $this->post($reconcile)->assertRedirect($treasuryPage)->assertSessionHasNoErrors();
                    $settled = DB::table('permit_renewal_treasury_adjustments')->find($adjustment->id);
                    expect($settled->status)->toBe('supplement_confirmed')
                        ->and((int) $settled->confirmed_minor)->toBe(63_000)
                        ->and($settled->simulation_reference)->toBe('SIM-RENEWAL-SUPPLEMENT-'.$adjustment->id);
                    $this->get($treasuryPage)->assertOk()->assertSee('Supplemental receipting is pending.');
                    $receiptRoute = route('admin.permit-treasury.renewal-supplement.receipt', $renewalPayment);
                    $date = now()->toDateString();
                    $this->post($receiptRoute, ['receipt_number' => $originalReceipt->receipt_number, 'receipt_date' => $date])
                        ->assertSessionHasErrors('receipt_number');
                    $this->assertDatabaseMissing('business_permit_receipts', ['renewal_adjustment_id' => $adjustment->id]);
                    DB::table('permit_renewal_treasury_adjustments')->where('id', $adjustment->id)->update(['confirmed_minor' => 62_999]);
                    $this->post($receiptRoute, ['receipt_number' => 'TEST-SUPPLEMENTAL-OR', 'receipt_date' => $date])
                        ->assertSessionHasErrors('treasury_correction');
                    $this->assertDatabaseMissing('business_permit_receipts', ['renewal_adjustment_id' => $adjustment->id]);
                } else {
                    expect($adjustment->status)->toBe('treasury_review')->and($adjustment->simulation_reference)->toBeNull();
                    $this->get(route('admin.permit-treasury.index'))->assertOk()->assertSee('Treasury review required');
                    $this->get($treasuryPage)->assertOk()->assertSee('Awaiting Treasury decision on the overpayment.');
                    $this->post($generate)->assertSessionHasErrors('treasury_correction');
                    $decision = route('admin.permit-treasury.renewal-decrease.resolve', $renewalPayment);
                    foreach (['credit', 'refund'] as $disposition) {
                        DB::beginTransaction();
                        try {
                            $reference = 'TEST-DECREASE-'.strtoupper($disposition);
                            $input = ['disposition' => $disposition, 'reference' => $reference, 'amount' => '630.00', 'confirmed' => '1'];
                            $this->post($decision, array_replace($input, ['amount' => '629.99']))->assertSessionHasErrors('treasury_correction');
                            $this->post($decision, array_replace($input, ['confirmed' => '0']))->assertSessionHasErrors('confirmed');
                            expect($authorize)->toThrow(ValidationException::class, 'Permit release is on hold');

                            $this->post($decision, $input)->assertRedirect($treasuryPage)->assertSessionHasNoErrors();
                            $this->post($decision, $input)->assertRedirect($treasuryPage)->assertSessionHasNoErrors();
                            $this->post($decision, array_replace($input, ['reference' => 'TEST-DIFFERENT']))
                                ->assertSessionHasErrors('treasury_correction');
                            $resolution = DB::table('permit_renewal_treasury_resolutions')->where('adjustment_id', $adjustment->id)->sole();
                            expect($resolution->disposition)->toBe($disposition)
                                ->and((int) $resolution->amount_minor)->toBe(63_000);
                            $this->get($treasuryPage)->assertOk()->assertSee('Reconciled total ₱13,905.00')
                                ->assertSee('Simulated '.$disposition.' ₱630.00');

                            $authorized = $release->authorize($draft->id, 'TEST-DECREASE-AUTH', true, $approver->id, $approver->name);
                            $permitNumber = 'TEST-DECREASE-PERMIT';
                            $today = now()->toDateString();
                            $issuanceId = app(PermitIssuanceWorkflow::class)->issue($draft->id, [
                                'permit_number' => $permitNumber, 'issued_on' => $today, 'valid_from' => $today,
                                'valid_until' => now()->addYear()->toDateString(), 'municipality' => 'Test Municipality',
                                'signatory_name' => 'Test Mayor', 'signatory_title' => 'Mayor', 'heading' => 'Test Renewal',
                                'statement' => 'Test statement', 'issue_confirmed' => true,
                            ], $approver->id, $approver->name);
                            $release->release($draft->id, $permitNumber, $draft->owner_name, $approver->id, $approver->name);
                            $decreasedPermit = DB::table('business_permit_issuances')->find($issuanceId);
                            $verification = app(PublicPermitVerification::class);
                            expect($verification->find($decreasedPermit->verification_reference)['permit_number'])->toBe($permitNumber)
                                ->and((int) DB::table('business_permit_authorizations')->find($authorized)->receipt_id)->toBe($receipt)
                                ->and(DB::table('business_permit_receipts')->where('collection_id', $originalCollection->id)->count())->toBe(1)
                                ->and(DB::table('business_permit_receipts')->find($receipt))->toEqual($originalReceipt)
                                ->and($invoice->fresh()->getAttributes())->toEqual($originalInvoice);
                            DB::table('permit_renewal_treasury_resolutions')->where('id', $resolution->id)->update(['reference' => 'TAMPERED']);
                            expect($verification->find($decreasedPermit->verification_reference))->toBeNull();
                        } finally {
                            DB::rollBack();
                        }
                    }
                }

                expect($authorize)->toThrow(ValidationException::class, 'Permit release is on hold')
                    ->and(DB::table('business_permit_assessments')->find($assessmentId))->toEqual($approved)
                    ->and(DB::table('business_permit_payment_requests')->find($renewalPayment))->toEqual($confirmed)
                    ->and(DB::table('business_permit_collections')->find($originalCollection->id))->toEqual($originalCollection)
                    ->and(DB::table('business_permit_receipts')->find($receipt))->toEqual($originalReceipt)
                    ->and($invoice->fresh()->getAttributes())->toEqual($originalInvoice)
                    ->and(DB::table('business_permit_authorizations')->where('application_id', $draft->id)->exists())->toBeFalse();
            } finally {
                DB::rollBack();
            }
        }
        themes()->set($storefrontTheme);
        $this->actingAs($customer, 'customer');

        $issuedOn = now()->toDateString();
        $validFrom = now()->addYear()->addDay()->toDateString();
        $validUntil = now()->addYears(2)->toDateString();
        $renewedNumber = 'TEST-RENEWED-PERMIT';
        $authorization = $release->authorize($draft->id, 'TEST-RENEWAL-AUTH', true, $approver->id, $approver->name);
        $renewedId = app(PermitIssuanceWorkflow::class)->issue($draft->id, [
            'permit_number' => $renewedNumber, 'issued_on' => $issuedOn,
            'valid_from' => $validFrom, 'valid_until' => $validUntil, 'municipality' => 'Test Municipality',
            'signatory_name' => 'Test Mayor', 'signatory_title' => 'Mayor', 'heading' => 'Test Renewal',
            'statement' => 'Test statement', 'issue_confirmed' => true,
        ], $approver->id, $approver->name);
        $renewed = DB::table('business_permit_issuances')->find($renewedId);
        $verificationUrl = route('permits.verify', ['reference' => $renewed->verification_reference]);
        $this->get($verificationUrl)->assertNotFound();
        $release->release($draft->id, $renewedNumber, $draft->owner_name, $approver->id, $approver->name);
        $this->get($verificationUrl)->assertOk()->assertSee($renewedNumber)->assertSee($number)
            ->assertSee($issuedOn)->assertSee($validFrom.' to '.$validUntil)->assertSee('Validity has not started');
        $this->get(route('business-permits.document', $draft))->assertOk()->assertHeader('Content-Type', 'application/pdf');
        expect((int) DB::table('business_permit_authorizations')->find($authorization)->receipt_id)->toBe($receipt)
            ->and(DB::table('permit_workflow_runs')->where('application_id', $draft->id)->value('completed_at'))->not->toBeNull()
            ->and(DB::table('business_permit_issuances')->find($issued->id)->pdf_hash)->toBe($issued->pdf_hash);
    } finally {
        $this->app->instance('env', 'testing');
    }
});
