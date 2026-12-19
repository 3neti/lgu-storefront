<?php

namespace App\Deployment;

use Closure;
use Dotenv\Dotenv;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Validator;
use RuntimeException;
use Symfony\Component\Process\Process;

final class LaravelCloudApply
{
    public const DEFAULT_MYSQL_SIZE = 'mysql-flex-512mb';

    private const CLOUD_URL = 'https://cloud.laravel.com';

    private array $state;
    private string $statePath;
    private string $token;

    public function run(array $plan, ?string $statePath, ?string $secretsPath, bool $commission, bool $useCloudUrl): array
    {
        if (! $statePath || ! is_dir(dirname($statePath)) || is_link($statePath) || is_link($statePath.'.lock')) {
            throw new RuntimeException('Supply a private local --state file path.');
        }

        $this->statePath = $statePath;
        $mask = umask(0077);
        try {
            $lock = @fopen($statePath.'.lock', 'c');
        } finally {
            umask($mask);
        }
        if (! $lock || ! flock($lock, LOCK_EX | LOCK_NB)) {
            throw new RuntimeException('Could not acquire the deployment state lock.');
        }
        try {
            $this->token = $this->cloudToken();

            return $this->apply($plan, $secretsPath, $commission, $useCloudUrl);
        } finally {
            fclose($lock);
        }
    }

    private function apply(array $plan, ?string $secretsPath, bool $commission, bool $useCloudUrl): array
    {
        $cloud = $plan['cloud'];
        $release = $plan['release'];
        $target = array_diff_key($cloud, array_flip(['php_version', 'node_version', 'bootstrap_timeout_seconds']));
        $fingerprintInputs = [$release, $plan['bootstrap_manifest'], $plan['database'], $useCloudUrl];
        $fingerprint = $this->fingerprint($target, $fingerprintInputs);
        $this->verifyRemoteRelease($cloud, $release);
        $this->state = is_file($this->statePath)
            ? json_decode(file_get_contents($this->statePath), true, flags: JSON_THROW_ON_ERROR)
            : ['schema' => 'lgu.deployment.state.v1', 'fingerprint' => $fingerprint, 'resources' => [], 'pending' => []];
        $storedFingerprint = $this->state['fingerprint'] ?? null;
        if (($this->state['schema'] ?? null) !== 'lgu.deployment.state.v1' || ! is_string($storedFingerprint)
            || ($storedFingerprint !== $fingerprint && $storedFingerprint !== $this->legacyMysqlFingerprint($target, $fingerprintInputs))) {
            throw new RuntimeException('The state file belongs to another deployment plan or release.');
        }
        $this->state['fingerprint'] = $fingerprint;
        $credentials = $commission ? $this->credentials($secretsPath) : null;
        $this->save($this->state);

        $app = $this->resource('application', $cloud['application'], 'name', 'application:list', [], 'application:create', [
            '--name='.$cloud['application'], '--repository='.$cloud['repository'], '--source-provider=github', '--region='.$cloud['region'],
        ]);
        $appDetails = $this->cloud('application:get', [$app, '--fields=id,name,region,repositoryFullName']);
        if (($appDetails['repositoryFullName'] ?? null) !== $cloud['repository'] || ($appDetails['region'] ?? null) !== $cloud['region']) {
            throw new RuntimeException('The Cloud application repository or region does not match the deployment.');
        }
        $environment = $this->resource('environment', $cloud['environment'], 'name', 'environment:list', [$app], 'environment:create', [
            $app, '--name='.$cloud['environment'], '--branch='.$cloud['source_branch'],
        ], allowDefault: true);
        $environmentDetails = $this->cloud('environment:get', [$environment, '--fields=id,url,vanityDomain,databaseSchemaId']);
        $cloudUrl = $this->state['bootstrap_url'] ?? rtrim((string) ($environmentDetails['url'] ?? ''), '/');
        if (! preg_match('#\Ahttps://[a-zA-Z0-9.-]+\z#', $cloudUrl)
            || (! $useCloudUrl && $cloudUrl !== $plan['bootstrap_manifest']['url'])) {
            throw new RuntimeException('The environment URL does not match the manifest. Use --cloud-url for a Cloud-managed URL.');
        }
        $plan['bootstrap_manifest']['url'] = $cloudUrl;
        $plan['runtime']['APP_URL'] = $cloudUrl;
        $plan['admin_url'] = $cloudUrl.'/admin/login';
        $this->save(array_replace($this->state, ['bootstrap_url' => $cloudUrl]));

        $clusterPlan = $cloud['database_cluster'];
        $mysql = $clusterPlan['type'] === 'laravel_mysql';
        $cluster = $this->resource('cluster', $clusterPlan['name'], 'name', 'database-cluster:list', [], 'database-cluster:create', [
            '--name='.$clusterPlan['name'], '--type='.$clusterPlan['type'], '--region='.$cloud['region'],
        ], createResource: $mysql ? fn () => $this->createMysqlCluster($clusterPlan, $cloud['region']) : null);
        $clusterDetails = $this->wait('database-cluster:get', $cluster, 'available');
        if (($clusterDetails['type'] ?? null) !== $clusterPlan['type'] || ($clusterDetails['region'] ?? null) !== $cloud['region']
            || ($mysql && data_get($clusterDetails, 'config.size') !== $clusterPlan['size'])) {
            throw new RuntimeException('The Cloud database cluster type, region, or size does not match the deployment.');
        }
        $database = $this->resource('database', $plan['database']['name'], 'name', 'database:list', [$cluster], 'database:create', [
            $cluster, '--name='.$plan['database']['name'],
        ]);
        if (filled($environmentDetails['databaseSchemaId'] ?? null) && $environmentDetails['databaseSchemaId'] !== $database) {
            throw new RuntimeException('The Cloud environment already has a different database attached.');
        }

        $secretName = 'LGU_INITIAL_ADMIN_'.strtoupper(substr($fingerprint, 0, 16));
        if ($credentials !== null && ! ($this->state['bootstrap_verified'] ?? false)) {
            $secret = $this->resource('admin_secret', $secretName, 'key', 'secret:list', [], 'secret:create', ['--name='.$secretName], $credentials['password']);
            $attached = $this->cloud('environment-secret:list', [$environment, '--fields=id,key']);
            if (! collect($attached)->contains('id', $secret)) {
                $this->cloud('environment-secret:attach', [$environment, $secret]);
            }
        }

        $this->allowFailedDeploymentRetry();
        if ($commission && ! ($this->state['bootstrap_verified'] ?? false) && isset($this->state['deployment'])
            && (array_key_exists('deployed_admin_secret', $this->state) || ! isset($this->state['bootstrap_command']))
            && ($this->state['deployed_admin_secret'] ?? null) !== $this->state['resources']['admin_secret']) {
            $next = $this->state;
            $next['superseded_deployments'][] = $next['deployment'];
            unset($next['deployment']);
            $this->save($next);
        }
        if (! isset($this->state['deployment'])) {
            $this->configureEnvironment($environment, $cloud, $database);
            $this->configureHealthProbes($environment, '/build/manifest.json');
            $runtime = $plan['runtime'] + ['APP_DEBUG' => 'false'];
            if ($plan['database']['driver'] === 'pgsql') {
                $runtime['DB_SSLMODE'] = 'require';
            }
            foreach ($runtime as $key => $value) {
                $this->cloud('environment:variables', [
                    $environment, '--action=set', '--key='.$key, '--value='.($value === false ? 'false' : $value), '--force',
                ]);
            }
        }

        $deployment = $this->deploy($cloud, $release, $app, $environment);
        $this->verifyCurrentDeployment($environment, $deployment, $cloud, $release);
        $payload = $this->remote($environment, $this->attestation(), 'release verification');
        if (trim($payload) !== $release['composer_lock_sha256']) {
            throw new RuntimeException('The runtime Composer lockfile differs from the published release.');
        }

        $noPendingMigrations = null;
        if ($commission) {
            if (! ($this->state['bootstrap_verified'] ?? false)) {
                $public = Http::withoutRedirecting()->timeout(10)->get($cloudUrl.'/install');
                if (! in_array($public->status(), [403, 404, 421, 503, 530], true)) {
                    throw new RuntimeException('The installer must remain inaccessible from the public URL before remote bootstrap.');
                }
            }
            $payload = $this->remote($environment, $this->bootstrap($plan, $credentials['email'], $secretName), 'bootstrap', $cloud['bootstrap_timeout_seconds'] + 120);
            if (! str_contains($payload, 'Ready for Admin review. Live pilot inactive.')) {
                throw new RuntimeException('Remote bootstrap did not report the required readiness and inactive pilot.');
            }
            $this->verifyCurrentDeployment($environment, $deployment, $cloud, $release);
            $noPendingMigrations = str_contains($payload, 'Nothing to migrate.');
            $next = array_replace($this->state, ['bootstrap_verified' => true, 'admin_url' => $plan['admin_url']]);
            $next['last_bootstrap_command_id'] = $next['bootstrap_command'];
            unset($next['bootstrap_command']);
            $this->save($next);
            if (! ($this->state['public_url_enabled'] ?? false)) {
                $this->configureHealthProbes($environment, '/up');
                $this->patch('environments/'.$environment, ['uses_vanity_domain' => true]);
                $this->save(array_replace($this->state, ['public_url_enabled' => true]));
            }
        }

        $plan['mode'] = 'apply';
        $plan['verification']['cloud_operations_executed'] = true;
        $plan['verification']['cloud_source_branch_verified'] = true;
        $plan['verification']['runtime_lockfile_verified'] = true;
        $plan['verification']['deployment_id'] = $deployment;
        $plan['verification']['cloud_resources'] = $this->state['resources'];
        $plan['verification']['remote_bootstrap_verified'] = $commission;
        $plan['verification']['bootstrap_had_no_pending_migrations'] = $noPendingMigrations;
        $plan['verification']['bootstrap_command_id'] = $this->state['last_bootstrap_command_id'] ?? null;
        $plan['verification']['public_url_enabled'] = $this->state['public_url_enabled'] ?? false;
        $plan['verification']['admin_url'] = $plan['admin_url'];

        return $plan;
    }

    private function fingerprint(array $target, array $inputs): string
    {
        return hash('sha256', json_encode([$target, ...$inputs], JSON_THROW_ON_ERROR));
    }

    private function legacyMysqlFingerprint(array $target, array $inputs): ?string
    {
        if (($target['database_cluster']['size'] ?? null) !== self::DEFAULT_MYSQL_SIZE) {
            return null;
        }

        unset($target['database_cluster']['size']);
        $target['cloud_cli_preview'][0][2] = '--name='.$target['database_cluster']['name'];
        array_splice($target['cloud_cli_preview'], 2, 0, [[
            'cloud', 'database-cluster:create', '--name='.$target['database_cluster']['name'],
            '--type=laravel_mysql', '--region='.$target['region'],
        ]]);

        return $this->fingerprint($target, $inputs);
    }

    private function configureEnvironment(string $environment, array $cloud, string $database): void
    {
        // The Cloud CLI does not currently expose PHP version or push-to-deploy settings.
        $this->patch('environments/'.$environment, [
            'branch' => $cloud['source_branch'], 'database_schema_id' => $database,
            'php_version' => $cloud['php_version'].':1', 'node_version' => $cloud['node_version'], 'uses_push_to_deploy' => false,
            'build_command' => $cloud['build_command'], 'deploy_command' => 'true', 'uses_vanity_domain' => false,
        ]);
    }

    private function configureHealthProbes(string $environment, string $path): void
    {
        $instances = $this->cloud('instance:list', [$environment, '--fields=id,type']);
        $web = array_values(array_filter($instances, fn ($instance) => ($instance['type'] ?? null) === 'app'));
        if (count($web) !== 1) {
            throw new RuntimeException('Expected exactly one web instance for the fresh Cloud environment.');
        }
        // Bagisto redirects /up to the installer until the database is bootstrapped.
        $probe = ['path' => $path, 'port' => 8080];
        $this->patch('instances/'.$this->id($web[0]), [
            'probes' => ['startup' => $probe, 'readiness' => $probe, 'liveness' => $probe],
        ]);
    }

    private function createMysqlCluster(array $cluster, string $region): array
    {
        $response = Http::acceptJson()->withToken($this->token)->timeout(30)->withoutRedirecting()
            ->post(self::CLOUD_URL.'/api/databases/clusters', [
                'name' => $cluster['name'],
                'type' => $cluster['type'],
                'version' => '8.4',
                'region' => $region,
                'create_default_database' => false,
                'config' => [
                    'size' => $cluster['size'],
                    'storage' => 5,
                    'is_public' => false,
                    'uses_scheduled_snapshots' => false,
                    'retention_days' => 0,
                ],
            ]);
        if (! $response->successful()) {
            $fields = array_keys((array) $response->json('errors', []));
            $detail = $fields ? ' Rejected settings: '.implode(', ', $fields).'.' : '';
            throw new RuntimeException('Laravel Cloud MySQL cluster creation failed with HTTP '.$response->status().'.'.$detail);
        }

        return ['id' => $response->json('data.id')];
    }

    private function patch(string $resource, array $settings): void
    {
        $response = Http::acceptJson()->withToken($this->token)->timeout(30)->withoutRedirecting()
            ->patch(self::CLOUD_URL.'/api/'.$resource, $settings);
        if (! $response->successful()) {
            $fields = array_keys((array) $response->json('errors', []));
            $detail = $fields ? ' Rejected settings: '.implode(', ', $fields).'.' : '';
            throw new RuntimeException('Laravel Cloud runtime configuration failed with HTTP '.$response->status().'.'.$detail);
        }
    }

    private function cloudToken(): string
    {
        $token = getenv('LARAVEL_CLOUD_TOKEN');
        if (! $token) {
            $home = getenv('HOME');
            $path = $home ? $home.'/.config/cloud/config.json' : null;
            $tokens = $path && is_readable($path) ? (json_decode(file_get_contents($path), true)['api_tokens'] ?? []) : [];
            $token = count($tokens) === 1 ? $tokens[0] : null;
        }
        if (! is_string($token) || $token === '') {
            throw new RuntimeException('Set LARAVEL_CLOUD_TOKEN to select the Cloud organization for apply.');
        }

        return $token;
    }

    private function allowFailedDeploymentRetry(): void
    {
        if (! isset($this->state['deployment']) || ($this->state['bootstrap_verified'] ?? false)) {
            return;
        }
        $id = $this->state['deployment'];
        $deployment = $this->cloud('deployment:get', [$id, '--fields=id,status']);
        if (preg_match('/fail|cancel|error/', (string) ($deployment['status'] ?? ''))) {
            $next = $this->state;
            $next['failed_deployments'][] = $id;
            unset($next['deployment']);
            $this->save($next);
        }
    }

    private function resource(string $key, string $name, string $field, string $list, array $listArgs, string $create, array $createArgs, ?string $input = null, bool $allowDefault = false, ?Closure $createResource = null): string
    {
        $matches = array_values(array_filter($this->cloud($list, $listArgs), fn ($resource) => is_array($resource) && ($resource[$field] ?? null) === $name));
        if (count($matches) > 1) {
            throw new RuntimeException("The Cloud {$key} identity is ambiguous.");
        }
        $known = $this->state['resources'][$key] ?? null;
        if ($known !== null) {
            if (($matches[0]['id'] ?? null) !== $known) {
                throw new RuntimeException("The recorded Cloud {$key} no longer matches.");
            }

            return $known;
        }
        if (($matches !== [] && ! isset($this->state['pending'][$key]) && ! $allowDefault)
            || ($matches === [] && isset($this->state['pending'][$key]))) {
            throw new RuntimeException("The Cloud {$key} cannot be safely recovered. Check the provider before resuming.");
        }
        if ($matches === []) {
            $next = $this->state;
            $next['pending'][$key] = true;
            $this->save($next);
            $resource = $createResource ? $createResource() : $this->cloud($create, $createArgs, $input);
        } else {
            $resource = $matches[0];
        }
        $id = $this->id($resource);
        $next = $this->state;
        $next['resources'][$key] = $id;
        unset($next['pending'][$key]);
        $this->save($next);

        return $id;
    }

    private function deploy(array $cloud, array $release, string $app, string $environment): string
    {
        if (isset($this->state['deployment'])) {
            return $this->state['deployment'];
        }
        $this->verifyRemoteRelease($cloud, $release);
        if (isset($this->state['pending']['deployment'])) {
            $deployments = $this->cloud('deployment:list', [$environment]);
            $previous = [...($this->state['failed_deployments'] ?? []), ...($this->state['superseded_deployments'] ?? [])];
            $matches = array_values(array_filter($deployments, fn ($deployment) => ($deployment['commitHash'] ?? null) === $release['commit']
                && ($deployment['branchName'] ?? null) === $cloud['source_branch'] && ! in_array($deployment['id'] ?? null, $previous, true)));
            if (count($matches) !== 1) {
                throw new RuntimeException('The interrupted Cloud deployment cannot be identified unambiguously.');
            }
            $id = $this->id($matches[0]);
        } else {
            $next = $this->state;
            $next['pending']['deployment'] = true;
            $this->save($next);
            $result = $this->cloud('deploy', [$app, $cloud['environment'], '--no-wait']);
            $id = $this->id(['id' => $result['deployment_id'] ?? null]);
        }
        $next = $this->state;
        $next['deployment'] = $id;
        $next['deployed_admin_secret'] = $next['resources']['admin_secret'] ?? null;
        unset($next['pending']['deployment']);
        $this->save($next);

        return $id;
    }

    private function verifyCurrentDeployment(string $environment, string $id, array $cloud, array $release): void
    {
        $deployment = $this->wait('deployment:get', $id, 'deployment.succeeded');
        $current = $this->cloud('environment:get', [$environment, '--fields=currentDeploymentId,usesPushToDeploy,phpMajorVersion']);
        if (($deployment['commitHash'] ?? null) !== $release['commit'] || ($deployment['branchName'] ?? null) !== $cloud['source_branch']
            || ($current['currentDeploymentId'] ?? null) !== $id || ($current['usesPushToDeploy'] ?? null) !== false
            || ($current['phpMajorVersion'] ?? null) !== $cloud['php_version']) {
            throw new RuntimeException('Laravel Cloud is not serving the exact release deployment.');
        }
    }

    private function verifyRemoteRelease(array $cloud, array $release): void
    {
        $repo = 'https://github.com/'.$cloud['repository'].'.git';
        $branch = 'refs/heads/'.$cloud['source_branch'];
        $tag = 'refs/tags/'.$release['tag'];
        $process = new Process(['git', 'ls-remote', '--exit-code', $repo, $branch, $tag, $tag.'^{}'], base_path(), timeout: 30);
        $process->run();
        $refs = [];
        foreach (explode("\n", trim($process->getOutput())) as $line) {
            $parts = explode("\t", $line, 2);
            if (count($parts) === 2) {
                $refs[$parts[1]] = $parts[0];
            }
        }
        if (! $process->isSuccessful() || ($refs[$branch] ?? null) !== $release['commit']
            || ($refs[$tag.'^{}'] ?? $refs[$tag] ?? null) !== $release['commit']) {
            throw new RuntimeException('The GitHub source branch and published tag must both point to the exact release commit.');
        }
    }

    private function credentials(?string $path): array
    {
        if (! $path || ! is_file($path) || (fileperms($path) & 0077) !== 0) {
            throw new RuntimeException('Remote commissioning requires a private --secrets file containing initial Admin credentials.');
        }
        try {
            $env = Dotenv::parse(file_get_contents($path));
        } catch (\Dotenv\Exception\ExceptionInterface) {
            throw new RuntimeException('The bootstrap secrets file is invalid.');
        }
        return Validator::make([
            'email' => $env['LGU_BOOTSTRAP_ADMIN_EMAIL'] ?? null,
            'password' => $env['LGU_BOOTSTRAP_ADMIN_PASSWORD'] ?? null,
        ], ['email' => 'required|email|max:255', 'password' => 'required|string|min:12|max:72'])->validate();
    }

    private function attestation(): string
    {
        return 'php -r '.escapeshellarg('echo hash_file("sha256", "composer.lock");');
    }

    private function bootstrap(array $plan, string $email, string $secretName): string
    {
        $program = <<<'PHP'
require 'vendor/autoload.php';
Dotenv\Dotenv::createUnsafeImmutable(getcwd())->safeLoad();
[$manifest, $hash, $driver, $email, $secret, $timeout] = array_slice($argv, 1);
$instance = json_decode($manifest, true, flags: JSON_THROW_ON_ERROR);
if (!hash_equals($hash, hash_file('sha256', 'composer.lock')) || getenv('XCHANGE_QR_ENABLED') !== 'false'
    || getenv('APP_URL') !== $instance['url'] || getenv('DB_CONNECTION') !== $driver) {
    fwrite(STDERR, "The release or inactive-pilot runtime settings do not match.\n");
    exit(1);
}
$env = [
    'APP_ENV' => 'local', 'APP_DEBUG' => 'false',
    'LGU_BOOTSTRAP_ADMIN_EMAIL' => $email, 'LGU_BOOTSTRAP_ADMIN_PASSWORD' => getenv($secret) ?: '',
];
if ($driver === 'pgsql') {
    $host = getenv('DB_DIRECT_HOST') ?: getenv('DB_HOST');
    if ($host && preg_match('/^(ep-[a-z0-9-]+)-pooler([.][a-z0-9.-]+[.]neon[.]tech)$/D', $host, $endpoint)) {
        $host = $endpoint[1].$endpoint[2];
    }
    if (!$host || str_contains($host, '-pooler')) {
        fwrite(STDERR, "A direct PostgreSQL bootstrap connection is required.\n");
        exit(1);
    }
    $env['DB_HOST'] = $host;
    $env['DB_PORT'] = getenv('DB_DIRECT_PORT') ?: (getenv('DB_PORT') ?: '5432');
    $env['DB_USERNAME'] = getenv('DB_DIRECT_USERNAME') ?: getenv('DB_USERNAME');
    $env['DB_PASSWORD'] = getenv('DB_DIRECT_PASSWORD') ?: getenv('DB_PASSWORD');
    $env['DB_SSLMODE'] = getenv('DB_DIRECT_SSLMODE') ?: (getenv('DB_SSLMODE') ?: 'require');
    $env['DB_URL'] = '';
}
$path = tempnam(sys_get_temp_dir(), 'lgu-cloud-bootstrap-');
if ($path === false) exit(1);
try {
    if (file_put_contents($path, $manifest) !== strlen($manifest)) {
        throw new RuntimeException('Could not write the remote bootstrap manifest.');
    }
    $process = new Symfony\Component\Process\Process(
        [PHP_BINARY, 'artisan', 'lgu:bootstrap', '--manifest='.$path, '--no-interaction', '--no-ansi'],
        env: $env, timeout: (int) $timeout,
    );
    $status = $process->run(static fn ($type, $buffer) => fwrite($type === 'err' ? STDERR : STDOUT, $buffer));
} finally {
    unlink($path);
}
exit($status);
PHP;
        $arguments = [$program, json_encode($plan['bootstrap_manifest'], JSON_THROW_ON_ERROR), $plan['release']['composer_lock_sha256'],
            $plan['database']['driver'], $email, $secretName, (string) $plan['cloud']['bootstrap_timeout_seconds']];

        return 'php -r '.implode(' ', array_map('escapeshellarg', $arguments));
    }

    private function remote(string $environment, string $command, string $label, int $timeout = 600): string
    {
        $bootstrap = $label === 'bootstrap';
        $id = $bootstrap ? ($this->state['bootstrap_command'] ?? null) : null;
        if ($id) {
            $previous = $this->cloud('command:get', [$id, '--fields=id,status,exitCode']);
            if (($previous['status'] ?? null) === 'command.failure' || ($previous['exitCode'] ?? 0) !== 0) {
                $id = null;
            }
        }
        if (! $id) {
            $response = $this->cloud('command:run', [$environment, '--cmd='.$command, '--no-monitor', '--fields=id']);
            $id = $this->id($response);
            if ($bootstrap) {
                $this->save(array_replace($this->state, ['bootstrap_command' => $id]));
            }
        }
        $result = $this->wait('command:get', $id, 'command.success', $timeout);
        if (($result['exitCode'] ?? null) !== 0) {
            throw new RuntimeException("Cloud {$label} did not exit successfully.");
        }

        return (string) ($result['output'] ?? '');
    }

    private function wait(string $operation, string $id, string $desired, int $timeout = 600): array
    {
        $deadline = hrtime(true) + $timeout * 1_000_000_000;
        do {
            $result = $this->cloud($operation, [$id]);
            $status = (string) ($result['status'] ?? '');
            if ($status === $desired || ($desired === 'available' && str_ends_with($status, '.available'))) {
                return $result;
            }
            if (preg_match('/fail|cancel|error/', $status)) {
                throw new RuntimeException("Cloud {$operation} failed for {$id}. Inspect the provider output before resuming.");
            }
            sleep(5);
        } while (hrtime(true) < $deadline);

        throw new RuntimeException("Cloud {$operation} is still pending for {$id}. Resume using the same state file.");
    }

    private function cloud(string $operation, array $args, ?string $input = null): array
    {
        $process = new Process(['cloud', $operation, ...$args, '--json', '--no-interaction', '--no-ansi'], base_path(), [
            'CLOUD_BASE_URL' => self::CLOUD_URL,
            'LARAVEL_CLOUD_TOKEN' => $this->token,
        ], timeout: 90);
        $process->setInput($input);
        $process->run();
        if (! $process->isSuccessful()) {
            throw new RuntimeException("Laravel Cloud {$operation} failed. Check Cloud access and provider status before resuming.");
        }
        $output = trim($process->getOutput());
        $data = json_decode($output, true);
        if (! is_array($data) && $operation === 'deploy') {
            foreach (explode("\n", $output) as $line) {
                $candidate = json_decode($line, true);
                if (is_array($candidate) && isset($candidate['deployment_id'])) {
                    $data = $candidate;
                }
            }
        }
        if (! is_array($data)) {
            throw new RuntimeException("Laravel Cloud {$operation} returned an unexpected response.");
        }

        return $data;
    }

    private function id(array $data): string
    {
        $id = $data['id'] ?? null;
        if (! is_string($id) || ! preg_match('/\A[a-zA-Z0-9_-]+\z/', $id)) {
            throw new RuntimeException('Laravel Cloud did not return a valid resource identity.');
        }

        return $id;
    }

    private function save(array $state): void
    {
        $temporary = tempnam(dirname($this->statePath), '.lgu-state-');
        if ($temporary === false) {
            throw new RuntimeException('Cannot write the deployment state.');
        }
        try {
            $json = json_encode($state, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT).PHP_EOL;
            if (file_put_contents($temporary, $json) !== strlen($json) || ! rename($temporary, $this->statePath)) {
                throw new RuntimeException('Cannot write the deployment state.');
            }
            $this->state = $state;
        } finally {
            if (is_file($temporary)) {
                unlink($temporary);
            }
        }
    }
}
