<?php

use App\Domain\BusinessPermits\ConfigurableWorkflowDefinition;

function exampleDraftWorkflow(): string
{
    return <<<'YAML'
workflow: permit
version: 1
start: review
steps:
  review:
    action: review_application
    assigned_to: bplo
    transitions: {accept: issue, correct: correction}
  correction:
    action: review_application
    assigned_to: applicant
    transitions: {resubmit: review}
  issue:
    action: issue_permit
    assigned_to: permit_officer
    transitions: {issued: done}
  done:
    action: complete
    assigned_to: system
    transitions: {}
YAML;
}

test('a draft graph supports correction loops with a completion path', function () {
    $definition = (new ConfigurableWorkflowDefinition)->validate(exampleDraftWorkflow());

    expect($definition['steps']['correction']['transitions']['resubmit'])->toBe('review');
});

test('a pinned definition rejects changes and invalid hashes', function () {
    $yaml = exampleDraftWorkflow();
    $validator = new ConfigurableWorkflowDefinition;

    expect($validator->validatePinned($yaml, hash('sha256', $yaml))['workflow'])->toBe('permit')
        ->and(fn () => $validator->validatePinned($yaml.' ', hash('sha256', $yaml)))->toThrow(RuntimeException::class)
        ->and(fn () => $validator->validatePinned($yaml, 'not-a-hash'))->toThrow(RuntimeException::class);
});

test('a draft graph rejects unknown actions, targets and unreachable or trapped steps', function () {
    $yaml = exampleDraftWorkflow();
    $invalid = [
        str_replace('action: issue_permit', 'action: execute_php', $yaml),
        str_replace('issued: done', 'issued: missing', $yaml),
        str_replace('accept: issue, correct: correction', 'accept: issue', $yaml),
        str_replace('issued: done', 'issued: issue', $yaml),
        str_replace('assigned_to: bplo', 'assigned_to: anyone', $yaml),
        str_replace('version: 1', 'version: 0', $yaml),
        $yaml."\nunsafe: true\n",
    ];

    foreach ($invalid as $draft) {
        expect(fn () => (new ConfigurableWorkflowDefinition)->validate($draft))->toThrow(RuntimeException::class);
    }
});
