<?php

use App\Domain\BusinessPermits\InstantCheckout;
use App\Domain\BusinessPermits\WorkflowDefinitionRepository;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Symfony\Component\Yaml\Yaml;

Artisan::command('permits:publish-staff-workflow {municipality} {actor} {--file=}', function (): void {
    $path = $this->option('file') ?: app_path('Domain/BusinessPermits/Definitions/staff-permit.v1.yaml');
    $yaml = is_file($path) ? file_get_contents($path) : false;
    if ($yaml === false) {
        throw new RuntimeException('Workflow YAML could not be read.');
    }

    $repository = app(WorkflowDefinitionRepository::class);
    $id = DB::transaction(function () use ($repository, $yaml) {
        $actor = (int) $this->argument('actor');
        $id = $repository->storeDraft($this->argument('municipality'), $yaml, $actor);
        $repository->publish($id, $actor);

        return $id;
    });
    $this->info("Published staff workflow definition {$id}.");
});

Artisan::command('permits:publish-development-renewal {definition} {actor}', function (): void {
    if (! app()->environment('local', 'testing')) {
        throw new RuntimeException('The historical renewal specimen is available only in development.');
    }

    $definition = DB::table('permit_workflow_definitions')->where('workflow', 'staff_permit')
        ->whereNotNull('published_at')->find((int) $this->argument('definition'));
    $actor = DB::table('admins')->where('status', true)->find((int) $this->argument('actor'));
    if (! $definition || ! $actor) {
        throw new RuntimeException('Supply a published staff workflow and an active development admin.');
    }

    $freshFish = Yaml::parseFile(base_path('tests/Fixtures/renewal-fresh-fish.yaml'));
    $rules = json_encode([
        'kind' => 'renewal_development', 'definition_id' => $definition->id,
        'skus' => [
            'MAYOR-FRESH-FISH-RETAILER' => $freshFish,
            'MAYOR-EGG-DEALER' => ['schedule' => Yaml::parseFile(base_path('tests/Fixtures/renewal-egg-dealer.yaml'))],
        ],
        'activity_groups' => [
            'MAYOR-EGG-DEALER+MAYOR-FRESH-FISH-RETAILER' => [
                'premises_fees' => ['solid-waste' => $freshFish['other_fees']['solid-waste']],
            ],
        ],
    ], JSON_THROW_ON_ERROR);
    $key = ['municipality_key' => $definition->municipality_key, 'fingerprint' => hash('sha256', $rules)];
    DB::table('permit_rule_revisions')->insertOrIgnore($key + [
        'rules' => $rules, 'published_by' => $actor->id, 'published_at' => now(),
    ]);
    $id = DB::table('permit_rule_revisions')->where($key)->sole()->id;

    $this->info("Published development renewal revision {$id}.");
})->purpose('Publish the local Fresh Fish Retailer and Egg Dealer renewal schedules');

Artisan::command('permits:reconcile-instant', function (): void {
    $database = DB::class;
    $instant = app(InstantCheckout::class);
    $rows = $database::table('permit_instant_checkouts as checkouts')
        ->join('business_permit_payment_requests as payments', 'payments.id', '=', 'checkouts.payment_id')
        ->whereNull('checkouts.fulfilled_at')->whereIn('payments.status', ['awaiting_payment', 'provider_confirmed', 'review_required'])
        ->where(fn ($query) => $query->whereNull('checkouts.checked_at')->orWhere('checkouts.checked_at', '<=', now()->subMinute()))
        ->orderBy('checkouts.checked_at')->limit(25)->pluck('checkouts.application_id');
    foreach ($rows as $id) {
        $database::table('permit_instant_checkouts')->where('application_id', $id)->update(['checked_at' => now()]);
        try {
            $instant->process($id);
        } catch (Throwable $exception) {
            $message = $exception instanceof ValidationException ? $exception->getMessage() : 'Fulfillment failed. Review application '.$id.'.';
            $database::table('permit_instant_checkouts')->where('application_id', $id)->whereNull('fulfilled_at')->update(['exception' => mb_substr($message, 0, 255)]);
            $this->warn('Application '.$id.': '.$message);
        }
    }
});

Artisan::command('permits:add-receipt-stock {pool} {numbers*}', function (): void {
    $data = Validator::make(['pool' => $this->argument('pool'), 'numbers' => $this->argument('numbers')], [
        'pool' => 'required|alpha_dash:ascii|max:64',
        'numbers' => 'required|array',
        'numbers.*' => ['required', 'distinct', 'max:100', 'regex:/\A[A-Z0-9][A-Z0-9\/-]*\z/'],
    ])->validate();
    DB::table('permit_receipt_stock')->insert(array_map(
        fn ($number) => ['pool' => $data['pool'], 'number' => $number], $data['numbers'],
    ));
    $this->info('Receipt stock added.');
});
