<?php

namespace App\Console\Commands;

use App\Domain\BusinessPermits\PilotActivation;
use Illuminate\Console\Command;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Symfony\Component\Yaml\Yaml;
use Webkul\Installer\Database\Seeders\DatabaseSeeder;

final class BootstrapLgu extends Command
{
    protected $signature = 'lgu:bootstrap {--manifest= : Path to the local instance YAML}';

    protected $description = 'Initialize an empty local LGU database and verify readiness for Admin commissioning';

    private const STATE = 'lgu_bootstrap_state';

    public function handle(): int
    {
        $path = $this->option('manifest');
        if (! $path || ! is_file($path) || ! app()->environment('local', 'testing') || app()->configurationIsCached()) {
            $this->error('Supply a local instance manifest and use uncached configuration in a local or testing environment.');

            return self::FAILURE;
        }

        $manifest = Validator::make(['instance' => Yaml::parseFile($path)], [
            'instance' => 'required|array:key,url,database',
            'instance.key' => ['required', 'regex:/\A[a-z][a-z0-9-]{0,63}\z/'],
            'instance.url' => 'required|url:http,https|max:255',
            'instance.database' => ['required', 'regex:/\A[a-zA-Z0-9_]{1,64}\z/'],
        ])->validate()['instance'];

        $db = DB::connection();
        $url = rtrim(config('app.url'), '/');
        $key = config('app.key');
        $actual = $db->getDriverName() === 'mysql' ? $db->selectOne('select database() as name', [], false)->name : null;
        if ($actual !== $manifest['database'] || $url !== rtrim($manifest['url'], '/') || ! $key || config('app.currency') !== 'PHP'
            || $db->getTablePrefix() !== '') {
            $this->error('The connected MySQL database and app URL must match the manifest. Set an application key and APP_CURRENCY=PHP, and leave the table prefix empty.');

            return self::FAILURE;
        }

        foreach (['build', 'themes/admin/default/build', 'themes/shop/default/build', 'workflow-editor'] as $directory) {
            $assetManifest = public_path($directory.'/manifest.json');
            $entries = is_file($assetManifest) ? json_decode(file_get_contents($assetManifest), true) : null;
            if (! $entries) {
                $this->error('Missing or invalid release asset manifest: '.$directory);

                return self::FAILURE;
            }
            foreach ($entries as $entry) {
                foreach ([...($entry['css'] ?? []), ...($entry['assets'] ?? []), $entry['file'] ?? ''] as $asset) {
                    if ($asset === '' || ! is_file(public_path($directory.'/'.$asset))) {
                        $this->error('Missing release asset in '.$directory);

                        return self::FAILURE;
                    }
                }
            }
        }

        $lock = 'lgu-bootstrap:'.substr(hash('sha256', $actual), 0, 40);
        if ((int) $db->selectOne('select get_lock(?, 0) as acquired', [$lock], false)->acquired !== 1) {
            $this->error('Another bootstrap is already running for this database.');

            return self::FAILURE;
        }

        try {
            return $this->install($manifest, $url, hash('sha256', $key));
        } finally {
            $db->selectOne('select release_lock(?)', [$lock], false);
        }
    }

    private function install(array $manifest, string $url, string $keyHash): int
    {
        $tables = array_map(fn ($row) => array_values((array) $row)[0], DB::select('show full tables'));
        $owned = in_array(self::STATE, $tables, true);
        $state = $owned ? DB::table(self::STATE)->where('id', 1)->first() : null;
        if ((! $state && array_diff($tables, [self::STATE]))
            || ($state && ($state->instance_key !== $manifest['key'] || $state->app_url !== $url || ! hash_equals($state->key_hash, $keyHash)))) {
            $this->error('Refusing to bootstrap a populated unclaimed database or an instance with a different identity or application key.');

            return self::FAILURE;
        }
        if (Schema::hasTable('permit_pilot_activations') && app(PilotActivation::class)->current() !== null) {
            $this->error('The live pilot must be inactive for local bootstrap.');

            return self::FAILURE;
        }

        $admin = null;
        if (! $state?->seeded_at) {
            $admin = Validator::make([
                'email' => getenv('LGU_BOOTSTRAP_ADMIN_EMAIL') ?: null,
                'password' => getenv('LGU_BOOTSTRAP_ADMIN_PASSWORD') ?: null,
            ], ['email' => 'required|email|max:255', 'password' => 'required|string|min:12|max:72'])->validate();
        }

        if (! $owned) {
            Schema::create(self::STATE, function (Blueprint $table) {
                $table->unsignedInteger('id')->primary();
                $table->string('instance_key', 64);
                $table->string('app_url');
                $table->char('key_hash', 64);
                $table->timestamp('seeded_at')->nullable();
            });
        }
        if (! $state) {
            DB::table(self::STATE)->insert(['id' => 1, 'instance_key' => $manifest['key'], 'app_url' => $url, 'key_hash' => $keyHash]);
        }

        if ($this->call('migrate', ['--force' => true]) !== self::SUCCESS) {
            return self::FAILURE;
        }

        if ($admin) {
            DB::transaction(function () use ($admin) {
                app(DatabaseSeeder::class)->setCommand($this)->run([
                    'default_locale' => 'en', 'allowed_locales' => ['en'],
                    'default_currency' => 'PHP', 'allowed_currencies' => ['PHP'],
                    'skip_admin_creation' => true,
                ]);
                DB::table('admins')->insert([
                    'name' => 'LGU Administrator', 'email' => $admin['email'], 'password' => bcrypt($admin['password']),
                    'role_id' => 1, 'status' => true, 'created_at' => now(), 'updated_at' => now(),
                ]);
                DB::table(self::STATE)->where('id', 1)->update(['seeded_at' => now()]);
            });
        }

        if (! is_link(public_path('storage')) && ! is_dir(public_path('storage')) && $this->call('storage:link') !== self::SUCCESS) {
            return self::FAILURE;
        }

        $this->info('Ready for Admin review. Live pilot inactive.');
        $this->line('Storefront: '.$url);
        $this->line('Admin: '.route('admin.session.create'));

        return self::SUCCESS;
    }
}
