
\Illuminate\Support\Facades\Artisan::command('permits:publish-staff-workflow {municipality} {actor} {--file=}', function (): void {
    $path = $this->option('file') ?: app_path('Domain/BusinessPermits/Definitions/staff-permit.v1.yaml');
    $yaml = is_file($path) ? file_get_contents($path) : false;
    if ($yaml === false) {
        throw new RuntimeException('Workflow YAML could not be read.');
    }

    $repository = app(\App\Domain\BusinessPermits\WorkflowDefinitionRepository::class);
    $id = \Illuminate\Support\Facades\DB::transaction(function () use ($repository, $yaml) {
        $actor = (int) $this->argument('actor');
        $id = $repository->storeDraft($this->argument('municipality'), $yaml, $actor);
        $repository->publish($id, $actor);

        return $id;
    });
    $this->info("Published staff workflow definition {$id}.");
});
