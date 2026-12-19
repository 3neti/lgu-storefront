<?php

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

require __DIR__.'/../../vendor/autoload.php';
require_once __DIR__.'/permit-recording-database-guard.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
if (! $app->environment('testing') || DB::connection()->getDatabaseName() !== getenv('LGU_RECORDING_DB')
    || ! isPermitRecordingDatabase(DB::connection()->getDriverName(), DB::connection()->getDatabaseName())) {
    throw new RuntimeException('Use a disposable bootstrap recording database.');
}

$admin = DB::table('admins')->sole();
if ($admin->email !== 'preparer@recording.test' || ! Hash::check('RecordingOnly2026!', $admin->password)
    || DB::table('products')->exists() || DB::table('business_permit_applications')->exists()
    || ! DB::table('lgu_bootstrap_state')->whereNotNull('seeded_at')->exists()) {
    throw new RuntimeException('Expected an empty catalogue and the original bootstrap operator after the rerun.');
}
foreach (['Verifier', 'Approver'] as $role) {
    DB::table('admins')->insert([
        'name' => 'Recorder '.$role, 'email' => strtolower($role).'@recording.test',
        'password' => Hash::make('RecordingOnly2026!'), 'role_id' => $admin->role_id, 'status' => true,
        'created_at' => now(), 'updated_at' => now(),
    ]);
}
