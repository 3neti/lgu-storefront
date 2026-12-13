<?php

use App\Domain\BusinessPermits\ConfigurableWorkflowDefinition;
use App\Domain\BusinessPermits\StaffWorkflowEvidenceValidator;

function reviewedWorkflow(): string
{
    return <<<'YAML'
workflow: staff_permit
version: 1
start: review
steps:
  review: {action: review_application, assigned_to: bplo, transitions: {approved: assess, changes_requested: amend}}
  amend: {action: amend_application, assigned_to: applicant, transitions: {resubmitted: review}}
  assess: {action: prepare_assessment, assigned_to: assessor, transitions: {submitted: verify}}
  verify: {action: verify_assessment, assigned_to: verifier, transitions: {verified: approve}}
  approve: {action: approve_assessment, assigned_to: treasurer, transitions: {approved: payment}}
  payment: {action: collect_payment, assigned_to: applicant, transitions: {confirmed: collection}}
  collection: {action: record_collection, assigned_to: treasury, transitions: {recorded: receipt}}
  receipt: {action: record_official_receipt, assigned_to: treasury, transitions: {recorded: authorization}}
  authorization: {action: authorize_permit, assigned_to: permit_officer, transitions: {authorized: issue}}
  issue: {action: issue_permit, assigned_to: permit_officer, transitions: {issued: release}}
  release: {action: release_permit, assigned_to: permit_officer, transitions: {released: done}}
  done: {action: complete, assigned_to: system, transitions: {}}
YAML;
}

test('a staff workflow can finish only after each evidence-producing outcome', function () {
    $validator = new StaffWorkflowEvidenceValidator(new ConfigurableWorkflowDefinition);
    expect($validator->validate(reviewedWorkflow())['workflow'])->toBe('staff_permit');
});

test('every correction path must return through review before reaching assessment', function () {
    $validator = new StaffWorkflowEvidenceValidator(new ConfigurableWorkflowDefinition);
    $yaml = str_replace('resubmitted: review', 'resubmitted: assess', reviewedWorkflow());
    expect(fn () => $validator->validate($yaml))->toThrow(RuntimeException::class);
});

test('publication evidence validation rejects bypasses, unsupported actions, outcomes and assignments', function () {
    $validator = new StaffWorkflowEvidenceValidator(new ConfigurableWorkflowDefinition);
    $yaml = reviewedWorkflow();
    foreach ([
        str_replace('approved: assess, changes_requested: amend', 'approved: assess, changes_requested: issue', $yaml),
        str_replace('confirmed: collection', 'cancelled: collection', $yaml),
        str_replace('assigned_to: treasurer', 'assigned_to: assessor', $yaml),
        str_replace('action: record_collection', 'action: route_offices', $yaml),
    ] as $invalid) {
        expect(fn () => $validator->validate($invalid))->toThrow(RuntimeException::class);
    }
});
