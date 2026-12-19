<?php

namespace App\Console\Commands;

use App\Deployment\LaravelCloudApply;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use JsonException;
use LBHurtado\XDeploy\Contracts\DeploymentCompatibilityCheckerContract;
use LBHurtado\XDeploy\Contracts\DeploymentManifestResolverContract;
use RuntimeException;
use Symfony\Component\Process\Process;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

final class DeployLgu extends Command
{
    protected $signature = 'lgu:deploy {action=continuous : Deployment action}
        {--adapter=local : local or laravel-cloud}
        {--instance= : Path to the instance YAML}
        {--compiled= : Write the preview plan to a new local JSON file}
        {--evidence= : Write the verification result to a new local JSON file}
        {--state= : Private local deployment state file for apply and resume}
        {--secrets= : Private env file containing the initial Admin credentials}
        {--cloud-url : Use the Cloud-managed environment URL for bootstrap}
        {--dry-run : Preview the deployment without executing it}
        {--apply : Provision and deploy on Laravel Cloud}
        {--commission : Run remote bootstrap after exact-release verification}';

    protected $description = 'Validate an LGU deployment and preview its exact release and resource configuration';

    public function handle(LaravelCloudApply $cloudApply): int
    {
        try {
            $adapter = $this->option('adapter');
            $apply = $this->option('apply');
            $commission = $this->option('commission');
            if ($this->argument('action') !== 'continuous' || ($apply && ($adapter !== 'laravel-cloud' || $this->option('dry-run')))
                || (! $apply && ($commission || $this->option('state') || $this->option('secrets') || $this->option('cloud-url')))) {
                throw new RuntimeException('Use --apply with the laravel-cloud adapter for provisioning, or composer lgu:bootstrap for a local install.');
            }
            $instance = $this->instance($adapter);
            $this->checkOutputPaths();
            $plan = $this->plan($instance, $adapter);
            if ($apply) {
                $plan = $cloudApply->run($plan, $this->option('state'), $this->option('secrets'), $commission, $this->option('cloud-url'));
            }
            foreach (['compiled' => $plan, 'evidence' => $plan['verification']] as $option => $data) {
                if ($path = $this->option($option)) {
                    $this->write($path, $data);
                }
            }
            $this->output->writeln($this->json($plan));

            return self::SUCCESS;
        } catch (ValidationException $exception) {
            $this->error(implode(' ', $exception->validator->errors()->all()));
        } catch (ParseException) {
            $this->error('The instance manifest is not valid YAML.');
        } catch (JsonException) {
            $this->error('The release metadata or deployment state is not valid JSON.');
        } catch (RuntimeException $exception) {
            $this->error($exception->getMessage());
        }

        return self::FAILURE;
    }

    private function checkOutputPaths(): void
    {
        $paths = [];
        foreach (['state', 'compiled', 'evidence'] as $option) {
            if (! $path = $this->option($option)) {
                continue;
            }
            $directory = realpath(dirname($path));
            if (! $directory || ! is_writable($directory) || ($option !== 'state' && (file_exists($path) || is_link($path)))) {
                throw new RuntimeException('Use a new output file in an existing writable directory, or the existing state file when resuming.');
            }
            $paths[] = $directory.'/'.basename($path);
        }
        if (count(array_unique($paths)) !== count($paths)) {
            throw new RuntimeException('Use separate state, compiled plan, and evidence files.');
        }
    }

    private function instance(string $adapter): array
    {
        if (! in_array($adapter, ['local', 'laravel-cloud'], true)) {
            throw new RuntimeException('Choose the local or laravel-cloud adapter.');
        }
        $path = $this->option('instance');
        if (! $path || ! is_file($path) || ! is_readable($path)) {
            throw new RuntimeException('Supply a readable instance YAML using --instance.');
        }

        $cloud = $adapter === 'laravel-cloud';
        $input = Validator::make(['instance' => Yaml::parseFile($path)], [
            'instance' => 'required|array:schema,key,url,release,database,cloud',
            'instance.schema' => 'required|in:lgu.deployment.instance.v1',
            'instance.key' => ['required', 'regex:/\A[a-z][a-z0-9-]{0,47}\z/'],
            'instance.url' => ['required', $cloud ? 'url:https' : 'url:http,https', 'max:255', 'regex:#\Ahttps?://[a-zA-Z0-9.-]+(?::[0-9]+)?/?\z#'],
            'instance.release' => ['required', 'regex:/\Av[0-9]+\.[0-9]+\.[0-9]+\z/'],
            'instance.database' => 'required|array:driver,name',
            'instance.database.driver' => ['required', Rule::in($cloud ? ['mysql', 'pgsql'] : ['sqlite', 'mysql', 'pgsql'])],
            'instance.database.name' => 'required|string|max:4096',
            'instance.cloud' => $cloud ? 'required|array:region,environment,branch,app_name,mysql_cluster_size,bootstrap_timeout_seconds' : 'prohibited',
            'instance.cloud.app_name' => ['sometimes', 'required', 'regex:/\A[a-z][a-z0-9-]{0,47}\z/'],
            'instance.cloud.mysql_cluster_size' => ['sometimes', 'required', 'regex:/\A[a-z0-9][a-z0-9.-]{0,47}\z/'],
            'instance.cloud.bootstrap_timeout_seconds' => ['sometimes', 'required', 'integer', 'between:60,900'],
            'instance.cloud.region' => ['required_with:instance.cloud', 'regex:/\A[a-z][a-z0-9-]{1,31}\z/'],
            'instance.cloud.environment' => ['required_with:instance.cloud', 'regex:/\A[a-z][a-z0-9-]{0,31}\z/'],
            'instance.cloud.branch' => ['required_with:instance.cloud', 'regex:#\A[a-zA-Z0-9][a-zA-Z0-9._/-]{0,127}\z#'],
        ])->validate()['instance'];

        $database = $input['database']['name'];
        $validDatabase = $input['database']['driver'] === 'sqlite'
            ? str_starts_with($database, '/') && str_ends_with($database, '.sqlite') && ! str_contains($database, "\0")
            : preg_match('/\A[a-z][a-z0-9_]{0,62}\z/', $database);
        if (! $validDatabase) {
            throw new RuntimeException('Supply a valid server database name or an absolute .sqlite path for local SQLite.');
        }

        if (isset($input['cloud']['mysql_cluster_size']) && $input['database']['driver'] !== 'mysql') {
            throw new RuntimeException('Set cloud.mysql_cluster_size only for a MySQL deployment.');
        }

        return $input;
    }

    private function plan(array $instance, string $adapter): array
    {
        $tag = $instance['release'];
        $driver = $instance['database']['driver'];
        $firstSupportedRelease = match ($driver) {
            'sqlite' => '0.1.2',
            'pgsql' => '0.1.3',
            default => '0.1.0',
        };
        if (version_compare(substr($tag, 1), $firstSupportedRelease, '<')) {
            throw new RuntimeException("The {$driver} bootstrap requires release v{$firstSupportedRelease} or newer.");
        }
        $commit = trim($this->git('rev-parse', '--verify', 'refs/tags/'.$tag.'^{commit}'));
        $lock = $this->git('show', $commit.':composer.lock');
        $project = json_decode($this->git('show', $commit.':composer.json'), true);
        if (($project['name'] ?? null) !== '3neti/lgu-storefront' || ! isset($project['scripts']['lgu:bootstrap'])) {
            throw new RuntimeException('The release tag does not identify an LGU Composer project with bootstrap support.');
        }
        $lockPath = tempnam(sys_get_temp_dir(), 'lgu-deploy-lock-');
        if ($lockPath === false) {
            throw new RuntimeException('Could not prepare the release lockfile for x-deploy.');
        }

        try {
            if (file_put_contents($lockPath, $lock) !== strlen($lock)) {
                throw new RuntimeException('Could not prepare the release lockfile for x-deploy.');
            }
            config([
                'x-deploy.instance.id' => $instance['key'],
                'x-deploy.instance.environment' => $instance['cloud']['environment'] ?? 'local',
                'x-deploy.instance.region' => $instance['cloud']['region'] ?? null,
                'x-deploy.manifest.git_commit' => $commit,
                'x-deploy.manifest.branch' => $instance['cloud']['branch'] ?? null,
                'x-deploy.manifest.composer_lock_path' => $lockPath,
            ]);
            $manifest = app(DeploymentManifestResolverContract::class)->resolve();
            $check = app(DeploymentCompatibilityCheckerContract::class)->check($manifest);
        } finally {
            unlink($lockPath);
        }
        if (! $check->passed || $manifest->packages === []) {
            throw new RuntimeException('x-deploy compatibility check failed. '.implode(' ', $check->issues));
        }

        $url = rtrim($instance['url'], '/');
        return [
            'schema' => 'lgu.deployment.plan.v1',
            'mode' => 'dry-run',
            'adapter' => $adapter,
            'instance' => $instance['key'],
            'release' => ['tag' => $tag, 'commit' => $commit, 'composer_lock_sha256' => $manifest->composerLockHash],
            'database' => $instance['database'],
            'bootstrap_manifest' => ['key' => $instance['key'], 'url' => $url, 'database' => $instance['database']['name']],
            'runtime' => ['APP_URL' => $url, 'APP_CURRENCY' => 'PHP', 'DB_CONNECTION' => $driver, 'XCHANGE_QR_ENABLED' => false],
            'cloud' => $adapter === 'laravel-cloud' ? $this->cloud($instance) : null,
            'admin_url' => $url.'/admin/login',
            'verification' => [
                'instance' => $instance['key'],
                'adapter' => $adapter,
                'database_driver' => $driver,
                'release_tag' => $tag,
                'x_deploy' => $check->toArray(),
                'manifest_schema' => $manifest->schema,
                'package_count' => count($manifest->packages),
                'release_commit' => $commit,
                'composer_lock_sha256' => $manifest->composerLockHash,
                'cloud_operations_executed' => false,
                'cloud_source_branch_verified' => false,
                'live_pilot_activation_requested' => false,
            ],
        ];
    }

    private function cloud(array $instance): array
    {
        $cloud = $instance['cloud'];
        $name = 'lgu-'.$instance['key'];
        $application = $cloud['app_name'] ?? $name;
        $databaseType = $instance['database']['driver'] === 'pgsql' ? 'neon_serverless_postgres' : 'laravel_mysql';
        $build = 'composer install --no-dev --no-interaction --prefer-dist && npm ci && npm run build:workflow-editor';

        return [
            'repository' => '3neti/lgu-storefront',
            'application' => $application,
            'region' => $cloud['region'],
            'environment' => $cloud['environment'],
            'source_branch' => $cloud['branch'],
            'php_version' => '8.4',
            'node_version' => '22',
            'database_cluster' => ['name' => $name, 'type' => $databaseType]
                + ($databaseType === 'laravel_mysql' ? ['size' => $cloud['mysql_cluster_size'] ?? LaravelCloudApply::DEFAULT_MYSQL_SIZE] : []),
            'bootstrap_timeout_seconds' => (int) ($cloud['bootstrap_timeout_seconds'] ?? 600),
            'document_root' => 'public',
            'build_command' => $build,
            'cloud_cli_preview' => [
                ['cloud', 'application:create', '--name='.$application, '--repository=3neti/lgu-storefront', '--source-provider=github', '--region='.$cloud['region']],
                ['cloud', 'environment:create', '<application-id>', '--name='.$cloud['environment'], '--branch='.$cloud['branch']],
                ...($databaseType === 'laravel_mysql' ? [] : [
                    ['cloud', 'database-cluster:create', '--name='.$name, '--type='.$databaseType, '--region='.$cloud['region']],
                ]),
                ['cloud', 'database:create', '<cluster-id>', '--name='.$instance['database']['name']],
                ['cloud', 'environment:update', '<environment-id>', '--database-id=<database-id>', '--build-command='.$build],
                ['cloud', 'deploy', '<application-id>', $cloud['environment']],
            ],
            'steps' => [
                'Verify the remote source branch resolves to the release commit before deployment.',
                'Create or identify the Cloud application and its environment. Bind the configured HTTPS domain.',
                'Create and attach the dedicated database. Use a direct PostgreSQL connection for bootstrap.',
                'Configure credentials, the application key, private storage, a queue worker and the scheduler.',
                'Deploy and verify the running commit and lockfile hash against the release.',
                'Bootstrap the empty instance and confirm that the live pilot is inactive.',
                'Open Guided Commissioning in Bagisto Admin.',
            ],
        ];
    }

    private function git(string ...$arguments): string
    {
        $process = new Process(['git', ...$arguments], base_path());
        $process->run();
        if (! $process->isSuccessful()) {
            throw new RuntimeException('The exact release tag and its files must be available in the controller checkout.');
        }

        return $process->getOutput();
    }

    private function write(string $path, array $data): void
    {
        $mask = umask(0077);
        try {
            $file = @fopen($path, 'x');
        } finally {
            umask($mask);
        }
        if (! $file) {
            throw new RuntimeException('Use a new output file in an existing writable directory.');
        }
        try {
            $json = $this->json($data).PHP_EOL;
            if (fwrite($file, $json) !== strlen($json)) {
                throw new RuntimeException('Could not write the complete deployment preview.');
            }
        } finally {
            fclose($file);
        }
    }

    private function json(array $data): string
    {
        return json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }
}
