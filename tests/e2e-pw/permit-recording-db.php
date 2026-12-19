<?php

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

require __DIR__.'/../../vendor/autoload.php';
require_once __DIR__.'/permit-recording-database-guard.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$operation = $argv[1] ?? '';
$target = $argv[2] ?? '';
$db = DB::connection();
$driver = $db->getDriverName();
if (! in_array($operation, ['create', 'empty', 'drop'], true) || ! in_array($driver, ['mysql', 'pgsql'], true)
    || ! isPermitRecordingDatabase($driver, $target) || ! $app->environment('local')) {
    throw new RuntimeException('Only a disposable recording database may be created or dropped from a local installation.');
}
$source = $db->getDatabaseName();
if (! preg_match('/\A[a-zA-Z0-9_]+\z/', $source) || $source === $target) {
    throw new RuntimeException('Invalid source database.');
}
if ($driver === 'pgsql') {
    if ($operation === 'drop') {
        $db->unprepared('DROP DATABASE IF EXISTS "'.$target.'"');
    } elseif ($operation === 'empty') {
        $db->unprepared('CREATE DATABASE "'.$target.'"');
        echo "Empty disposable PostgreSQL database ready.\n";
    } else {
        throw new RuntimeException('PostgreSQL recordings require a fresh bootstrap.');
    }

    exit;
}
if ($operation === 'drop') {
    $db->unprepared("DROP DATABASE IF EXISTS `{$target}`");
    exit;
}
$db->unprepared("CREATE DATABASE `{$target}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
if ($operation === 'empty') {
    echo "Empty disposable database ready.\n";
    exit;
}
try {
    $allowPrefixes = ['attribute_', 'categor', 'channel_', 'country_', 'product_', 'theme_'];
    $allowTables = ['attributes', 'products', 'channels', 'countries', 'currencies', 'currency_exchange_rates', 'customer_groups', 'inventory_sources', 'locales', 'migrations', 'tax_categories', 'tax_rates'];
    $blank = in_array(getenv('PERMIT_RECORDING_PROFILE'), ['blank-store', 'riverglen', 'operator-handoff', 'measured-fees', 'paired-measured-fees', 'riverglen-renewal', 'riverglen-prior-renewal', 'riverglen-broader-renewal', 'building-permit', 'building-browser', 'riverglen-building', 'excavation-permit', 'demolition-permit', 'demolition-corrections', 'demolition-approved-corrections', 'demolition-issued-qr', 'demolition-treasury', 'excavation-corrections', 'excavation-approved-corrections', 'excavation-issued-qr', 'excavation-treasury', 'building-corrections', 'building-approved-corrections', 'building-issued-qr', 'building-treasury'], true);
    foreach ($db->select('SHOW FULL TABLES WHERE Table_type = "BASE TABLE"') as $row) {
        $table = array_values((array) $row)[0];
        if (! preg_match('/\A[a-zA-Z0-9_]+\z/', $table)) {
            throw new RuntimeException('Unexpected table name.');
        }
        $db->unprepared("CREATE TABLE `{$target}`.`{$table}` LIKE `{$source}`.`{$table}`");
        if ($blank && ($table === 'products' || str_starts_with($table, 'product_'))) {
            continue;
        }
        if (in_array($table, $allowTables, true) || collect($allowPrefixes)->contains(fn ($prefix) => str_starts_with($table, $prefix))) {
            $db->unprepared("INSERT INTO `{$target}`.`{$table}` SELECT * FROM `{$source}`.`{$table}`");
        }
    }
    $password = Hash::make('RecordingOnly2026!');
    foreach ([['Recorder Preparer', 'preparer@recording.test'], ['Recorder Verifier', 'verifier@recording.test'], ['Recorder Approver', 'approver@recording.test']] as [$name, $email]) {
        $db->table("{$target}.admins")->insert(['name' => $name, 'email' => $email, 'password' => $password, 'role_id' => 1, 'status' => 1, 'created_at' => now(), 'updated_at' => now()]);
    }
    $db->table("{$target}.roles")->insert(['id' => 1, 'name' => 'Recording only', 'permission_type' => 'all', 'permissions' => '[]', 'created_at' => now(), 'updated_at' => now()]);
    if (getenv('PERMIT_RECORDING_PROFILE') === 'pricing') {
        $db->table("{$target}.permit_offices")->insert([
            ['municipality_key' => 'browser-test', 'code' => 'treasury', 'name' => 'Treasury'],
            ['municipality_key' => 'browser-test', 'code' => 'engineering', 'name' => 'Engineering'],
        ]);
    }
    echo "Disposable recording database ready.\n";
} catch (Throwable $exception) {
    $db->unprepared("DROP DATABASE `{$target}`");
    throw $exception;
}
