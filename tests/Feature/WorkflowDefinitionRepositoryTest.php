<?php

use App\Domain\BusinessPermits\ConfigurableWorkflowDefinition;
use App\Domain\BusinessPermits\WorkflowDefinitionRepository;
use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Facade;

test('workflow drafts are versioned by municipality and reject altered or duplicate content', function () {
    $capsule = new Manager;
    $capsule->addConnection(['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
    $database = $capsule->getConnection();
    $container = new Container;
    $container->instance('db.schema', $database->getSchemaBuilder());
    $previous = Facade::getFacadeApplication();
    Facade::setFacadeApplication($container);

    try {
        $migration = require __DIR__.'/../../database/migrations/2026_12_13_170538_create_permit_workflow_definitions_table.php';
        $migration->up();
        $repository = new WorkflowDefinitionRepository($database, new ConfigurableWorkflowDefinition);
        $yaml = <<<'YAML'
workflow: permit
version: 1
start: review
steps:
  review:
    action: review_application
    assigned_to: bplo
    transitions: {accept: done}
  done:
    action: complete
    assigned_to: system
    transitions: {}
YAML;
        $repository->storeDraft('municipality_a', $yaml, 1);
        $repository->storeDraft('municipality_b', $yaml, 1);
        $repository->storeDraft('municipality_a', str_replace('version: 1', 'version: 2', $yaml), 1);
        expect($repository->loadDraft('municipality_a', 'permit', 1)['version'])->toBe(1)
            ->and($repository->loadDraft('municipality_a', 'permit', 2)['version'])->toBe(2)
            ->and(fn () => $repository->storeDraft('municipality_a', $yaml, 1))->toThrow(QueryException::class)
            ->and(fn () => $repository->loadDraft('municipality_c', 'permit', 1))->toThrow(RuntimeException::class);
        $database->table('permit_workflow_definitions')->where('municipality_key', 'municipality_a')->where('version', 1)->update(['definition' => $yaml.' ']);
        expect(fn () => $repository->loadDraft('municipality_a', 'permit', 1))->toThrow(RuntimeException::class);
    } finally {
        Facade::setFacadeApplication($previous);
    }
});
