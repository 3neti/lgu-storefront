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
            'instance.database' => 'required|string|max:4096',
        ])->validate()['instance'];

        $db = DB::connection();
        $url = rtrim(config('app.url'), '/');
        $key = config('app.key');
        $driver = $db->getDriverName();
        $actual = match ($driver) {
            'mysql' => $db->selectOne('select database() as name', [], false)->name,
            'pgsql' => $db->selectOne('select current_database() as name', [], false)->name,
            'sqlite' => $db->getDatabaseName(),
            default => null,
        };
        if ($actual !== $manifest['database'] || $url !== rtrim($manifest['url'], '/') || ! $key || config('app.currency') !== 'PHP'
            || $db->getTablePrefix() !== '') {
            $this->error('The connected database and app URL must match the manifest. Set an application key and APP_CURRENCY=PHP, and leave the table prefix empty.');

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

        if ($driver === 'sqlite') {
            return $this->installSqlite($manifest, $url, hash('sha256', $key));
        }

        if (! preg_match('/\A[a-zA-Z0-9_]{1,64}\z/', $actual)) {
            $this->error('Supply a valid database name.');

            return self::FAILURE;
        }

        if ($driver === 'pgsql') {
            return $this->installPostgres($manifest, $url, hash('sha256', $key));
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

    private function installPostgres(array $manifest, string $url, string $keyHash): int
    {
        $db = DB::connection();
        if ($db->selectOne('select current_schema() as name', [], false)->name !== 'public') {
            $this->error('Use the public schema of a dedicated PostgreSQL database for bootstrap.');

            return self::FAILURE;
        }

        $lock = 'lgu-bootstrap:public';
        if (! $db->selectOne('select pg_try_advisory_lock(hashtextextended(?, 0)) as acquired', [$lock], false)->acquired) {
            $this->error('Another bootstrap is already running for this database.');

            return self::FAILURE;
        }

        try {
            return $this->install($manifest, $url, $keyHash);
        } finally {
            $db->selectOne('select pg_advisory_unlock(hashtextextended(?, 0))', [$lock], false);
        }
    }

    private function installSqlite(array $manifest, string $url, string $keyHash): int
    {
        $path = $manifest['database'];
        if (! extension_loaded('pdo_sqlite') || ! str_starts_with($path, '/') || str_contains($path, "\0")
            || ! is_dir(dirname($path)) || ! str_ends_with($path, '.sqlite') || is_link($path)
            || (file_exists($path) && ! is_file($path))) {
            $this->error('SQLite requires pdo_sqlite and an absolute .sqlite file path in an existing directory.');

            return self::FAILURE;
        }

        $lockPath = $path.'.bootstrap.lock';
        if (is_link($lockPath) || (file_exists($lockPath) && ! is_file($lockPath))) {
            $this->error('The SQLite bootstrap lock path must be a regular file.');

            return self::FAILURE;
        }

        $previousMask = umask(0077);
        try {
            $lock = @fopen($lockPath, 'c+b');
        } finally {
            umask($previousMask);
        }
        if (! $lock) {
            $this->error('Could not open the SQLite bootstrap lock file.');

            return self::FAILURE;
        }

        try {
            if (! flock($lock, LOCK_EX | LOCK_NB)) {
                $this->error('Another bootstrap is already running for this database.');

                return self::FAILURE;
            }

            if (! is_file($path)) {
                $previousMask = umask(0077);
                try {
                    $file = @fopen($path, 'x+b');
                } finally {
                    umask($previousMask);
                }
                if (! $file) {
                    $this->error('Could not create the local SQLite database file.');

                    return self::FAILURE;
                }
                fclose($file);
            }

            $version = DB::selectOne('select sqlite_version() as version')->version;
            if (version_compare($version, '3.44.0', '<')) {
                $this->error('SQLite 3.44 or newer is required by the local catalog and reporting queries.');

                return self::FAILURE;
            }

            return $this->install($manifest, $url, $keyHash);
        } finally {
            fclose($lock);
        }
    }

    private function install(array $manifest, string $url, string $keyHash): int
    {
        $schema = match (DB::connection()->getDriverName()) {
            'sqlite' => 'main',
            'pgsql' => 'public',
            default => $manifest['database'],
        };
        $tables = Schema::getTableListing($schema, false);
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
