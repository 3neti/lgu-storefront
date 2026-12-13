<?php

use App\Domain\BusinessPermits\ApplicationStatus;
use App\Domain\BusinessPermits\ApplicationWorkflow;
use App\Domain\BusinessPermits\ApplicationWorkflowDefinition;
use App\Domain\BusinessPermits\BusinessPermitApplication;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;
use Webkul\Customer\Models\Customer;

uses(TestCase::class);

test('version one loads and rejects a different fingerprint or missing version', function () {
    $definitions = app(ApplicationWorkflowDefinition::class);
    $definition = $definitions->load(1);
    expect($definition['initial_state'])->toBe('draft')
        ->and($definition['transitions']['submit']['from'])->toBe(['draft', 'changes_requested']);
    expect(fn () => $definitions->load(1, str_repeat('0', 64)))->toThrow(RuntimeException::class)
        ->and(fn () => $definitions->load(99))->toThrow(RuntimeException::class);
});

test('definition validation rejects unknown actions, missing states, unsafe destinations and unreachable states', function () {
    $definitions = app(ApplicationWorkflowDefinition::class);
    $yaml = file_get_contents(app_path('Domain/BusinessPermits/Definitions/application.v1.yaml'));
    $invalid = [
        str_replace('  start_review:', '  invented_action:', $yaml),
        str_replace("  reviewed:\n    editable: false\n", '', $yaml),
        str_replace('    to: submitted', '    to: reviewed', $yaml),
        str_replace("  request_changes:\n    from: [under_review]", "  request_changes:\n    from: [changes_requested]", $yaml),
        str_replace('version: 1', 'version: 2', $yaml),
    ];
    foreach ($invalid as $definition) {
        expect(fn () => $definitions->validate($definition, 1))->toThrow(RuntimeException::class);
    }
});

test('an application pins its definition and refuses transitions if the fingerprint is changed', function () {
    $customer = Customer::factory()->create();
    $application = BusinessPermitApplication::factory()->create(['customer_id' => $customer->id]);
    $expectedHash = app(ApplicationWorkflowDefinition::class)->hash(1);
    expect($application->fresh()->workflow_version)->toBe(1)->and($application->fresh()->workflow_definition_hash)->toBe($expectedHash);
    DB::table('business_permit_applications')->where('id', $application->id)->update(['workflow_definition_hash' => str_repeat('0', 64)]);
    expect(fn () => app(ApplicationWorkflow::class)->submit($application->id, $customer->id, 'Applicant'))->toThrow(RuntimeException::class);
    expect($application->fresh()->status)->toBe(ApplicationStatus::Draft)
        ->and(DB::table('business_permit_application_events')->where('application_id', $application->id)->count())->toBe(0);
});

test('each transition records the pinned definition version and fingerprint', function () {
    $customer = Customer::factory()->create();
    $application = BusinessPermitApplication::factory()->create(['customer_id' => $customer->id]);
    app(ApplicationWorkflow::class)->submit($application->id, $customer->id, 'Applicant');
    $event = DB::table('business_permit_application_events')->where('application_id', $application->id)->first();
    expect($event->workflow_version)->toBe(1)->and($event->workflow_definition_hash)->toBe($application->fresh()->workflow_definition_hash);
});
