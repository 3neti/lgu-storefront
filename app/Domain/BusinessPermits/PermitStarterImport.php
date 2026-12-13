<?php

namespace App\Domain\BusinessPermits;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\Yaml\Yaml;
use Webkul\User\Models\RoleProxy;

class PermitStarterImport
{
    public function preview(string $municipality): array
    {
        abort_unless(bouncer()->hasPermission('settings.roles.create'), 403);
        $template = Yaml::parseFile(__DIR__.'/Definitions/commissioning-starters.v1.yaml');
        $plan = ['municipality' => $municipality, 'version' => $template['version'], 'offices' => [], 'roles' => []];

        foreach ($template['offices'] as $code => $name) {
            $existing = DB::table('permit_offices')->where('municipality_key', $municipality)->where('code', $code)->first();
            $plan['offices'][$code] = ['name' => $existing->name ?? $name, 'action' => $existing ? 'skip' : 'create'];
        }

        $roleModel = RoleProxy::modelClass();
        $knownPermissions = array_column(config('acl', []), 'key');
        foreach ($template['roles'] as $code => $role) {
            $name = $municipality.' · '.$role['name'];
            $tracked = DB::table('permit_starter_roles')->where('municipality_key', $municipality)->where('template_code', $code)->first();
            $existing = $tracked
                ? $roleModel::query()->find($tracked->role_id)
                : $roleModel::query()->where('name', $name)->first();
            $permissions = $role['permissions'];
            $blocked = array_diff($permissions, $knownPermissions) || ! bouncer()->canGrantPermissions('custom', $permissions);
            $plan['roles'][$code] = [
                'name' => $existing?->name ?? $name,
                'permissions' => $permissions,
                'action' => $tracked || $existing ? 'skip' : ($blocked ? 'blocked' : 'create'),
            ];
        }

        return $plan;
    }

    public function fingerprint(array $plan): string
    {
        return hash('sha256', json_encode($plan, JSON_THROW_ON_ERROR));
    }

    public function import(string $municipality, string $fingerprint): void
    {
        DB::transaction(function () use ($municipality, $fingerprint) {
            DB::table('permit_commissioning_settings')->insertOrIgnore(['id' => 1]);
            DB::table('permit_commissioning_settings')->where('id', 1)->lockForUpdate()->first();
            $plan = $this->preview($municipality);
            if (! hash_equals($fingerprint, $this->fingerprint($plan))) {
                throw ValidationException::withMessages(['starter_import' => 'The import preview changed. Review a fresh preview.']);
            }
            if (in_array('blocked', array_column($plan['roles'], 'action'), true)) {
                throw ValidationException::withMessages(['starter_import' => 'The importer cannot grant every permission required by the starter roles.']);
            }

            foreach ($plan['offices'] as $code => $office) {
                if ($office['action'] === 'create') {
                    DB::table('permit_offices')->insert([
                        'municipality_key' => $municipality, 'code' => $code, 'name' => $office['name'],
                        'created_at' => now(), 'updated_at' => now(),
                    ]);
                }
            }
            $roleModel = RoleProxy::modelClass();
            foreach ($plan['roles'] as $code => $role) {
                if ($role['action'] === 'create') {
                    $record = $roleModel::query()->create([
                        'name' => $role['name'], 'description' => 'Municipal permit workflow starter role',
                        'permission_type' => 'custom', 'permissions' => $role['permissions'],
                    ]);
                    DB::table('permit_starter_roles')->insert([
                        'municipality_key' => $municipality, 'template_code' => $code, 'role_id' => $record->id,
                    ]);
                }
            }
        });
    }
}
