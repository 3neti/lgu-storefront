<?php

use App\Http\Controllers\BusinessPermitApplicationController;
use App\Http\Controllers\Domain\BusinessPermits\AssessmentController;
use App\Http\Controllers\Domain\BusinessPermits\BuildingPermitController;
use App\Http\Controllers\Domain\BusinessPermits\FixedBusinessFeePublicationController;
use App\Http\Controllers\Domain\BusinessPermits\OfficeCoordinationController;
use App\Http\Controllers\Domain\BusinessPermits\PaymentController;
use App\Http\Controllers\Domain\BusinessPermits\PermitClassificationController;
use App\Http\Controllers\Domain\BusinessPermits\PermitCommissioningController;
use App\Http\Controllers\Domain\BusinessPermits\PermitDocumentController;
use App\Http\Controllers\Domain\BusinessPermits\PermitInboxController;
use App\Http\Controllers\Domain\BusinessPermits\PermitPdfTemplateController;
use App\Http\Controllers\Domain\BusinessPermits\PermitQuestionImportController;
use App\Http\Controllers\Domain\BusinessPermits\PermitReleaseController;
use App\Http\Controllers\Domain\BusinessPermits\PermitStaffMaintenanceController;
use App\Http\Controllers\Domain\BusinessPermits\PermitStarterImportController;
use App\Http\Controllers\Domain\BusinessPermits\PriorPermitImportController;
use App\Http\Controllers\Domain\BusinessPermits\PublicPermitVerificationController;
use App\Http\Controllers\Domain\BusinessPermits\RenewalFeeController;
use App\Http\Controllers\Domain\BusinessPermits\StaffReviewController;
use App\Http\Controllers\Domain\BusinessPermits\SubmitApplicationController;
use App\Http\Controllers\Domain\BusinessPermits\TreasuryController;
use App\Http\Controllers\Domain\BusinessPermits\WorkflowDefinitionController;
use App\Http\Controllers\NewBusinessPermitController;
use App\Http\Controllers\PermitQuestionIntakeController;
use App\Http\Middleware\RememberPermitApplicationDestination;
use Illuminate\Support\Facades\Route;
use Webkul\Core\Http\Middleware\NoCacheMiddleware;
use Webkul\Shop\Http\Middleware\AuthenticateCustomer;

Route::get('/permits/verify/{reference}', PublicPermitVerificationController::class)->where('reference', '[a-f0-9]{32}')->middleware([NoCacheMiddleware::class, 'throttle:30,1'])->name('permits.verify');

Route::get('/services/new-business-permit', [NewBusinessPermitController::class, 'show'])
    ->middleware(NoCacheMiddleware::class)->name('business-permits.start');
Route::post('/services/new-business-permit', [NewBusinessPermitController::class, 'store'])
    ->middleware([NoCacheMiddleware::class, 'throttle:30,1'])->name('business-permits.start.store');

Route::get('/business-permits/new', [BusinessPermitApplicationController::class, 'create'])->middleware([NoCacheMiddleware::class, RememberPermitApplicationDestination::class, AuthenticateCustomer::class])->name('business-permits.create');
Route::post('/business-permits/configure', PermitQuestionIntakeController::class)
    ->middleware([NoCacheMiddleware::class, 'throttle:30,1'])->name('business-permits.configure');

Route::get('/services/building-permit', [BuildingPermitController::class, 'show'])
    ->middleware([NoCacheMiddleware::class, RememberPermitApplicationDestination::class, AuthenticateCustomer::class])->defaults('permitService', 'building-permit')->name('building-permits.start');

Route::get('/services/excavation-permit', [BuildingPermitController::class, 'show'])
    ->middleware([NoCacheMiddleware::class, RememberPermitApplicationDestination::class, AuthenticateCustomer::class])->defaults('permitService', 'excavation-permit')->name('excavation-permits.start');

Route::get('/services/{permitService}', [BuildingPermitController::class, 'show'])
    ->where('permitService', '[a-z][a-z0-9-]+')
    ->middleware([NoCacheMiddleware::class, RememberPermitApplicationDestination::class, AuthenticateCustomer::class])->name('project-permits.start');

Route::middleware([AuthenticateCustomer::class, NoCacheMiddleware::class])->group(function () {
    Route::post('/services/excavation-permit', [BuildingPermitController::class, 'submit'])->middleware('throttle:10,1')->defaults('permitService', 'excavation-permit')->name('excavation-permits.submit');
    Route::post('/services/building-permit', [BuildingPermitController::class, 'submit'])->middleware('throttle:10,1')->defaults('permitService', 'building-permit')->name('building-permits.submit');
    Route::post('/services/{permitService}', [BuildingPermitController::class, 'submit'])
        ->where('permitService', '[a-z][a-z0-9-]+')->middleware('throttle:10,1')->name('project-permits.submit');
    Route::get('/business-permits', [BusinessPermitApplicationController::class, 'index'])->name('business-permits.index');
    Route::get('/business-permits/inbox', [PermitInboxController::class, 'index'])->name('business-permits.inbox');
    Route::post('/business-permits/inbox/{kind}/{reference}', [PermitInboxController::class, 'open'])
        ->whereIn('kind', ['assessment', 'receipt', 'permit'])->whereNumber('reference')->name('business-permits.inbox.open');
    Route::post('/business-permits', [BusinessPermitApplicationController::class, 'store'])->name('business-permits.store');
    Route::post('/business-permits/prior/{prior}/renew', [BusinessPermitApplicationController::class, 'renewImported'])
        ->whereNumber('prior')->name('business-permits.prior.renew');
    Route::post('/business-permits/{businessPermit}/renew', [BusinessPermitApplicationController::class, 'renew'])->name('business-permits.renew');
    Route::post('/business-permits/{businessPermit}/building-documents/replace', [BuildingPermitController::class, 'replace'])
        ->middleware('throttle:10,1')->name('building-permits.documents.replace');
    Route::get('/business-permits/{businessPermit}/edit', [BusinessPermitApplicationController::class, 'edit'])->name('business-permits.edit');
    Route::put('/business-permits/{businessPermit}', [BusinessPermitApplicationController::class, 'update'])->name('business-permits.update');
    Route::get('/business-permits/{businessPermit}/review', [SubmitApplicationController::class, 'review'])->name('business-permits.review');
    Route::post('/business-permits/{businessPermit}/submit', SubmitApplicationController::class)->name('business-permits.submit');
    Route::get('/business-permits/{businessPermit}/document', [PermitDocumentController::class, 'customer'])->name('business-permits.document');
    Route::get('/business-permits/{businessPermit}/receipt', [PermitDocumentController::class, 'receipt'])->name('business-permits.receipt');
    Route::get('/permit-payments/{payment}', [PaymentController::class, 'show'])->name('business-permits.payment.show');
    Route::post('/permit-payments/{payment}/initiate', [PaymentController::class, 'initiate'])->middleware('throttle:10,1')->name('business-permits.payment.initiate');
    Route::post('/permit-payments/{payment}/check', [PaymentController::class, 'check'])->middleware('throttle:30,1')->name('business-permits.payment.check');
});

Route::prefix(config('app.admin_url'))->middleware(['admin', NoCacheMiddleware::class])->group(function () {
    Route::prefix('permit-workflow/lines-of-business')->name('admin.permit-classifications.')->group(function () {
        Route::get('/', [PermitClassificationController::class, 'index'])->name('index');
        Route::post('/', [PermitClassificationController::class, 'store'])->name('store');
        Route::get('/template', [PermitClassificationController::class, 'template'])->name('template');
        Route::post('/preview', [PermitClassificationController::class, 'preview'])->name('preview');
        Route::post('/import', [PermitClassificationController::class, 'import'])->name('import');
        Route::put('/{code}', [PermitClassificationController::class, 'update'])->name('update');
        Route::post('/{code}/retire', [PermitClassificationController::class, 'retire'])->name('retire');
    });
    Route::get('/permit-workflow/offices', [PermitStaffMaintenanceController::class, 'offices'])->name('admin.permit-maintenance.offices');
    Route::post('/permit-workflow/offices', [PermitStaffMaintenanceController::class, 'createOffice'])->name('admin.permit-maintenance.offices.create');
    Route::put('/permit-workflow/offices/{office}/delegation', [PermitStaffMaintenanceController::class, 'saveDelegation'])->name('admin.permit-maintenance.offices.delegation');
    Route::put('/permit-workflow/offices/{office}', [PermitStaffMaintenanceController::class, 'updateOffice'])->name('admin.permit-maintenance.offices.update');
    Route::get('/permit-workflow/assignments', [PermitStaffMaintenanceController::class, 'assignments'])->name('admin.permit-maintenance.assignments');
    Route::put('/permit-workflow/assignments/{staff}/role', [PermitStaffMaintenanceController::class, 'assignRole'])->name('admin.permit-maintenance.assignments.role');
    Route::put('/permit-workflow/assignments/{staff}/office', [PermitStaffMaintenanceController::class, 'assignOffice'])->name('admin.permit-maintenance.assignments.office');
    Route::get('/permit-workflow/starters', [PermitStarterImportController::class, 'show'])->name('admin.permit-starters.show');
    Route::post('/permit-workflow/starters/preview', [PermitStarterImportController::class, 'preview'])->name('admin.permit-starters.preview');
    Route::post('/permit-workflow/starters/import', [PermitStarterImportController::class, 'import'])->name('admin.permit-starters.import');
    Route::get('/permit-workflow', [PermitCommissioningController::class, 'show'])->name('admin.permit-commissioning.show');
    Route::get('/permit-workflow/walkthrough-scripts', [PermitCommissioningController::class, 'walkthroughScripts'])->name('admin.permit-commissioning.walkthrough-scripts.index');
    Route::post('/permit-workflow/walkthrough-scripts/preview', [PermitCommissioningController::class, 'previewWalkthroughScript'])->middleware('throttle:20,1')->name('admin.permit-commissioning.walkthrough-scripts.preview');
    Route::post('/permit-workflow/walkthrough-scripts/launch', [PermitCommissioningController::class, 'launchWalkthrough'])->middleware('throttle:3,1')->name('admin.permit-commissioning.walkthrough-scripts.launch');
    Route::get('/permit-workflow/guide', [PermitCommissioningController::class, 'guide'])->name('admin.permit-commissioning.guide');
    Route::post('/permit-workflow/guide/walkthrough', [PermitCommissioningController::class, 'launchWalkthrough'])->middleware('throttle:3,1')->name('admin.permit-commissioning.guide.walkthrough');
    Route::get('/permit-workflow/guide/walkthrough/view', [PermitCommissioningController::class, 'showWalkthrough'])->name('admin.permit-commissioning.guide.walkthrough.view');
    Route::get('/permit-workflow/guide/walkthrough/frame', [PermitCommissioningController::class, 'walkthroughFrame'])->name('admin.permit-commissioning.guide.walkthrough.frame');
    Route::post('/permit-workflow/guide/walkthrough/input', [PermitCommissioningController::class, 'walkthroughInput'])->name('admin.permit-commissioning.guide.walkthrough.input');
    Route::post('/permit-workflow/pilot/{activation}/deactivate', [PermitCommissioningController::class, 'deactivatePilot'])->whereNumber('activation')->name('admin.permit-commissioning.pilot.deactivate');
    Route::post('/permit-workflow/pilot/activate', [PermitCommissioningController::class, 'activatePilot'])->name('admin.permit-commissioning.pilot.activate');
    Route::get('/permit-workflow/templates', [PermitPdfTemplateController::class, 'index'])->name('admin.permit-commissioning.templates.index');
    Route::get('/permit-workflow/templates/ipil-artwork', [PermitPdfTemplateController::class, 'ipilArtwork'])->name('admin.permit-commissioning.templates.ipil-artwork');
    Route::post('/permit-workflow/templates/ipil-draft', [PermitPdfTemplateController::class, 'saveIpilDraft'])->name('admin.permit-commissioning.templates.ipil-draft');
    Route::post('/permit-workflow/templates/ipil-merge', [PermitPdfTemplateController::class, 'mergeIpil'])->name('admin.permit-commissioning.templates.ipil-merge');
    Route::post('/permit-workflow/templates', [PermitPdfTemplateController::class, 'store'])->name('admin.permit-commissioning.templates.store');
    Route::get('/permit-workflow/templates/{template}/preview', [PermitPdfTemplateController::class, 'preview'])->whereNumber('template')->name('admin.permit-commissioning.templates.preview');
    Route::post('/permit-workflow/templates/{template}/publish', [PermitPdfTemplateController::class, 'publish'])->whereNumber('template')->name('admin.permit-commissioning.templates.publish');
    Route::post('/permit-workflow/templates/{template}/select', [PermitPdfTemplateController::class, 'select'])->whereNumber('template')->name('admin.permit-commissioning.templates.select');
    Route::get('/permit-workflow/definitions', [WorkflowDefinitionController::class, 'index'])->name('admin.permit-commissioning.definitions.index');
    Route::get('/permit-workflow/definitions/create', [WorkflowDefinitionController::class, 'create'])->name('admin.permit-commissioning.definitions.create');
    Route::post('/permit-workflow/definitions/preview', [WorkflowDefinitionController::class, 'preview'])->name('admin.permit-commissioning.definitions.preview');
    Route::post('/permit-workflow/definitions', [WorkflowDefinitionController::class, 'store'])->name('admin.permit-commissioning.definitions.store');
    Route::get('/permit-workflow/definitions/{definition}', [WorkflowDefinitionController::class, 'show'])->whereNumber('definition')->name('admin.permit-commissioning.definitions.show');
    Route::post('/permit-workflow/definitions/{definition}/publish', [WorkflowDefinitionController::class, 'publish'])->whereNumber('definition')->name('admin.permit-commissioning.definitions.publish');
    Route::get('/permit-workflow/questions', [PermitQuestionImportController::class, 'show'])->name('admin.permit-commissioning.questions.show');
    Route::post('/permit-workflow/questions/preview', [PermitQuestionImportController::class, 'preview'])->name('admin.permit-commissioning.questions.preview');
    Route::get('/permit-workflow/questions/{revision}', [PermitQuestionImportController::class, 'review'])->whereNumber('revision')->name('admin.permit-commissioning.questions.review');
    Route::post('/permit-workflow/questions/{revision}/publish', [PermitQuestionImportController::class, 'publish'])->whereNumber('revision')->name('admin.permit-commissioning.questions.publish');
    Route::post('/permit-workflow/questions/{revision}/select', [PermitQuestionImportController::class, 'select'])->whereNumber('revision')->name('admin.permit-commissioning.questions.select');
    Route::get('/permit-workflow/prior-permits', [PriorPermitImportController::class, 'show'])->name('admin.permit-commissioning.prior-permits.show');
    Route::post('/permit-workflow/prior-permits/preview', [PriorPermitImportController::class, 'preview'])->name('admin.permit-commissioning.prior-permits.preview');
    Route::post('/permit-workflow/prior-permits/import', [PriorPermitImportController::class, 'apply'])->name('admin.permit-commissioning.prior-permits.apply');
    Route::post('/permit-workflow/prior-permits/{prior}/match/preview', [PriorPermitImportController::class, 'previewMatch'])
        ->whereNumber('prior')->name('admin.permit-commissioning.prior-permits.match.preview');
    Route::post('/permit-workflow/prior-permits/{prior}/match/approve', [PriorPermitImportController::class, 'approveMatch'])
        ->whereNumber('prior')->name('admin.permit-commissioning.prior-permits.match.approve');
    Route::get('/permit-workflow/renewal-fees', [RenewalFeeController::class, 'show'])->name('admin.permit-commissioning.renewal-fees.show');
    Route::post('/permit-workflow/renewal-fees/preview', [RenewalFeeController::class, 'preview'])->name('admin.permit-commissioning.renewal-fees.preview');
    Route::post('/permit-workflow/renewal-fees/publish', [RenewalFeeController::class, 'publish'])->name('admin.permit-commissioning.renewal-fees.publish');
    Route::get('/permit-workflow/fees', [PermitCommissioningController::class, 'editFees'])->name('admin.permit-commissioning.fees.edit');
    Route::post('/permit-workflow/fees/calculate', [PermitCommissioningController::class, 'calculateFees'])->name('admin.permit-commissioning.fees.calculate');
    Route::get('/permit-workflow/fees/fixed/{draft}/review', [FixedBusinessFeePublicationController::class, 'review'])->whereNumber('draft')->name('admin.permit-commissioning.fixed-fees.review');
    Route::post('/permit-workflow/fees/fixed/{draft}/publish', [FixedBusinessFeePublicationController::class, 'publish'])->whereNumber('draft')->name('admin.permit-commissioning.fixed-fees.publish');
    Route::post('/permit-workflow/fees/fixed/select', [FixedBusinessFeePublicationController::class, 'select'])->name('admin.permit-commissioning.fixed-fees.select');
    Route::post('/permit-workflow/fees/review', [PermitCommissioningController::class, 'reviewFees'])->name('admin.permit-commissioning.fees.review');
    Route::get('/permit-workflow/rule-preview', [PermitCommissioningController::class, 'previewRules'])->name('admin.permit-commissioning.rule-preview');
    Route::post('/permit-workflow/rules/review', [PermitCommissioningController::class, 'reviewRules'])->name('admin.permit-commissioning.rules.review');
    Route::post('/permit-workflow/rules/publish', [PermitCommissioningController::class, 'publishRules'])->name('admin.permit-commissioning.rules.publish');
    Route::post('/permit-workflow/review', [PermitCommissioningController::class, 'review'])->name('admin.permit-commissioning.review');
    Route::post('/permit-workflow/publish', [PermitCommissioningController::class, 'publish'])->name('admin.permit-commissioning.publish');
    Route::post('/permit-workflow/services/{permitService}', [BuildingPermitController::class, 'commission'])
        ->where('permitService', '[a-z][a-z0-9-]+')->name('admin.permit-commissioning.service.publish');
    Route::post('/permit-workflow/excavation-permit', [BuildingPermitController::class, 'commission'])->defaults('permitService', 'excavation-permit')->name('admin.permit-commissioning.excavation.publish');
    Route::post('/permit-workflow/building-permit', [BuildingPermitController::class, 'commission'])->defaults('permitService', 'building-permit')->name('admin.permit-commissioning.building.publish');
    Route::get('/business-permits/{businessPermit}/building-documents/{kind}', [BuildingPermitController::class, 'document'])->name('admin.business-permits.building-document');
    Route::get('/business-permits', [StaffReviewController::class, 'index'])->name('admin.business-permits.index');
    Route::get('/business-permits/{businessPermit}', [StaffReviewController::class, 'show'])->name('admin.business-permits.show');
    Route::get('/permit-office-inbox', [OfficeCoordinationController::class, 'inbox'])->name('admin.business-permits.office-inbox');
    Route::get('/business-permits/{application}/offices', [OfficeCoordinationController::class, 'show'])->name('admin.business-permits.offices');
    Route::post('/business-permits/{application}/offices', [OfficeCoordinationController::class, 'update'])->name('admin.business-permits.offices.update');
    Route::post('/business-permits/{businessPermit}/review', [StaffReviewController::class, 'update'])->name('admin.business-permits.review');
});

Route::prefix(config('app.admin_url'))->middleware(['admin', NoCacheMiddleware::class])->group(function () {
    Route::get('/permit-assessments', [AssessmentController::class, 'index'])->name('admin.permit-assessments.index');
    Route::post('/permit-assessments/applications/{businessPermit}', [AssessmentController::class, 'start'])->name('admin.permit-assessments.start');
    Route::get('/permit-assessments/{assessment}', [AssessmentController::class, 'show'])->name('admin.permit-assessments.show');
    Route::post('/permit-assessments/{assessment}/lines', [AssessmentController::class, 'addLine'])->name('admin.permit-assessments.lines.add');
    Route::post('/permit-assessments/{assessment}/lines/{line}/receipt-group', [AssessmentController::class, 'assignReceiptGroup'])->name('admin.permit-assessments.lines.receipt-group');
    Route::post('/permit-assessments/{assessment}/lines/{line}/void', [AssessmentController::class, 'voidLine'])->name('admin.permit-assessments.lines.void');
    Route::post('/permit-assessments/{assessment}/renewal-correction', [AssessmentController::class, 'requestRenewalCorrection'])->name('admin.permit-assessments.renewal-correction');
    Route::post('/permit-assessments/{assessment}/submit', [AssessmentController::class, 'submit'])->name('admin.permit-assessments.submit');
    Route::post('/permit-assessments/{assessment}/verify', [AssessmentController::class, 'verify'])->name('admin.permit-assessments.verify');
    Route::post('/permit-assessments/{assessment}/approve', [AssessmentController::class, 'approve'])->name('admin.permit-assessments.approve');
});

Route::prefix(config('app.admin_url'))->middleware(['admin', NoCacheMiddleware::class])->post('/permit-assessments/{assessment}/payment', [PaymentController::class, 'prepare'])->name('admin.permit-payments.prepare');
Route::prefix(config('app.admin_url'))->middleware(['admin', NoCacheMiddleware::class, 'throttle:30,1'])->post('/permit-payments/{payment}/reconcile', [PaymentController::class, 'reconcile'])->name('admin.permit-payments.reconcile');

Route::prefix(config('app.admin_url'))->middleware(['admin', NoCacheMiddleware::class])->group(function () {
    Route::get('/permit-treasury', [TreasuryController::class, 'index'])->name('admin.permit-treasury.index');
    Route::get('/permit-treasury/reconciliation', [TreasuryController::class, 'reconciliation'])->name('admin.permit-treasury.reconciliation');
    Route::get('/permit-treasury/exceptions', [TreasuryController::class, 'exceptions'])->name('admin.permit-treasury.exceptions');
    Route::get('/permit-treasury/{payment}', [TreasuryController::class, 'show'])->name('admin.permit-treasury.show');
    Route::post('/permit-treasury/{payment}/recheck', [PaymentController::class, 'reconcile'])->middleware('throttle:30,1')->name('admin.permit-treasury.recheck');
    Route::post('/permit-treasury/{payment}/collection', [TreasuryController::class, 'collect'])->name('admin.permit-treasury.collect');
    Route::post('/permit-treasury/{payment}/services/{permitService}/reconcile', [TreasuryController::class, 'reconcileProjectCorrection'])
        ->where('permitService', '[a-z][a-z0-9-]+')->middleware('throttle:30,1')->name('admin.permit-treasury.service.reconcile');
    Route::post('/permit-treasury/{payment}/services/{permitService}/correction', [TreasuryController::class, 'correctProject'])
        ->where('permitService', '[a-z][a-z0-9-]+')->name('admin.permit-treasury.service.correction');
    Route::post('/permit-treasury/{payment}/excavation-payment/reconcile', [TreasuryController::class, 'reconcileProjectCorrection'])
        ->middleware('throttle:30,1')->defaults('permitService', 'excavation-permit')->name('admin.permit-treasury.excavation-payment.reconcile');
    Route::post('/permit-treasury/{payment}/building-payment/reconcile', [TreasuryController::class, 'reconcileProjectCorrection'])
        ->middleware('throttle:30,1')->defaults('permitService', 'building-permit')->name('admin.permit-treasury.building-payment.reconcile');
    Route::post('/permit-treasury/{payment}/renewal-payment/reconcile', [TreasuryController::class, 'reconcileRenewalCorrection'])->middleware('throttle:30,1')->name('admin.permit-treasury.renewal-payment.reconcile');
    Route::post('/permit-treasury/{payment}/excavation-correction', [TreasuryController::class, 'correctProject'])->defaults('permitService', 'excavation-permit')->name('admin.permit-treasury.excavation-correction');
    Route::post('/permit-treasury/{payment}/building-correction', [TreasuryController::class, 'correctProject'])->defaults('permitService', 'building-permit')->name('admin.permit-treasury.building-correction');
    Route::post('/permit-treasury/{payment}/renewal-correction', [TreasuryController::class, 'correctRenewal'])->name('admin.permit-treasury.renewal-correction');
    Route::post('/permit-treasury/{payment}/renewal-decrease/resolve', [TreasuryController::class, 'resolveDecrease'])->name('admin.permit-treasury.renewal-decrease.resolve');
    Route::post('/permit-treasury/{payment}/renewal-supplement/qr', [TreasuryController::class, 'generateSupplement'])->name('admin.permit-treasury.renewal-supplement.qr');
    Route::post('/permit-treasury/{payment}/renewal-supplement/reconcile', [TreasuryController::class, 'reconcileSupplement'])->name('admin.permit-treasury.renewal-supplement.reconcile');
    Route::post('/permit-treasury/{payment}/renewal-supplement/receipt', [TreasuryController::class, 'receiptSupplement'])->name('admin.permit-treasury.renewal-supplement.receipt');
    Route::post('/permit-treasury/{payment}/receipt', [TreasuryController::class, 'receipt'])->name('admin.permit-treasury.receipt');
});

Route::prefix(config('app.admin_url'))->middleware(['admin', NoCacheMiddleware::class])->group(function () {
    Route::get('/permit-release', [PermitReleaseController::class, 'index'])->name('admin.permit-release.index');
    Route::get('/permit-release/{application}', [PermitReleaseController::class, 'show'])->name('admin.permit-release.show');
    Route::get('/permit-release/{application}/document', [PermitDocumentController::class, 'staff'])->name('admin.permit-release.document');
    Route::post('/permit-release/{application}/authorize', [PermitReleaseController::class, 'authorizePermit'])->name('admin.permit-release.authorize');
    Route::post('/permit-release/{application}/issue', [PermitReleaseController::class, 'issue'])->name('admin.permit-release.issue');
    Route::post('/permit-release/{application}/release', [PermitReleaseController::class, 'release'])->name('admin.permit-release.release');
});
