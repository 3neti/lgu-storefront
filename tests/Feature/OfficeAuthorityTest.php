<?php

use App\Domain\BusinessPermits\OfficeAuthority;
use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Facade;

test('office membership requires an active administrator, membership and office in the correct municipality', function () {
    $capsule = new Manager;
    $capsule->addConnection(['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
    $database = $capsule->getConnection();
    $schema = $database->getSchemaBuilder();
    $schema->create('admins', function (Blueprint $table) {
        $table->increments('id');
        $table->boolean('status');
    });
    $container = new Container;
    $container->instance('db.schema', $schema);
    $previous = Facade::getFacadeApplication();
    Facade::setFacadeApplication($container);
    try {
        $migration = require __DIR__.'/../../database/migrations/2026_12_13_170707_create_permit_offices_and_memberships.php';
        $migration->up();
        $database->table('admins')->insert(['id' => 1, 'status' => true]);
        $officeId = $database->table('permit_offices')->insertGetId(['municipality_key' => 'town_a', 'code' => 'health', 'name' => 'Health', 'active' => true]);
        $database->table('permit_office_memberships')->insert(['office_id' => $officeId, 'admin_id' => 1, 'active' => true]);
        $authority = new OfficeAuthority($database);
        expect($authority->isActiveMember('town_a', $officeId, 1))->toBeTrue()
            ->and($authority->isActiveMember('town_b', $officeId, 1))->toBeFalse()
            ->and($authority->isActiveMember('town_a', $officeId, 2))->toBeFalse();
        $database->table('permit_office_memberships')->update(['active' => false]);
        expect($authority->isActiveMember('town_a', $officeId, 1))->toBeFalse();
        $database->table('permit_office_memberships')->update(['active' => true]);
        $database->table('permit_offices')->update(['active' => false]);
        expect($authority->isActiveMember('town_a', $officeId, 1))->toBeFalse();
        $database->table('permit_offices')->update(['active' => true]);
        $database->table('admins')->update(['status' => false]);
        expect($authority->isActiveMember('town_a', $officeId, 1))->toBeFalse();
    } finally {
        Facade::setFacadeApplication($previous);
    }
});
