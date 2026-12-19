<?php

use Dotenv\Dotenv;
use Dotenv\Exception\ExceptionInterface;
use Symfony\Component\Process\Process;

require dirname(__DIR__).'/vendor/autoload.php';

$root = dirname(__DIR__);
$args = [];
$envSource = null;
foreach (array_slice($argv, 1) as $arg) {
    if (str_starts_with($arg, '--env-file=')) {
        $envSource = substr($arg, strlen('--env-file='));
    } else {
        $args[] = $arg;
    }
}

try {
    $manifestArg = array_values(array_filter($args, fn ($arg) => str_starts_with($arg, '--manifest=')))[0] ?? null;
    if ($envSource !== null) {
        if (! $manifestArg || ! is_file(substr($manifestArg, strlen('--manifest='))) || ! is_readable($envSource)) {
            throw new RuntimeException('Supply readable files using --manifest= and --env-file=.');
        }
        if (is_file($root.'/bootstrap/cache/config.php')) {
            throw new RuntimeException('Clear the cached Laravel configuration before bootstrap.');
        }
        $path = $root.'/.env';
        $source = file_get_contents($envSource);
        $existing = is_file($path) ? Dotenv::parse(file_get_contents($path)) : [];
        $incoming = Dotenv::parse($source);
        $installedKey = $existing['APP_KEY'] ?? '';
        $key = $installedKey ?: ($incoming['APP_KEY'] ?? '');
        if (empty($incoming['DB_DATABASE']) || empty($incoming['APP_URL']) || ($incoming['APP_ENV'] ?? '') !== 'local'
            || ! in_array($incoming['DB_CONNECTION'] ?? '', ['mysql', 'pgsql', 'sqlite'], true) || ($incoming['APP_CURRENCY'] ?? '') !== 'PHP') {
            throw new RuntimeException('The environment file must configure a local app URL, a MySQL, PostgreSQL or SQLite database and PHP currency.');
        }
        if (! empty($existing['APP_KEY']) && ! empty($incoming['APP_KEY']) && $existing['APP_KEY'] !== $incoming['APP_KEY']) {
            throw new RuntimeException('The supplied application key differs from the installed key.');
        }

        unset($existing['APP_KEY'], $incoming['APP_KEY']);
        $scaffold = Dotenv::parse(file_get_contents($root.'/.env.example'));
        unset($scaffold['APP_KEY']);
        if ($existing && $existing != $scaffold && $existing != $incoming) {
            throw new RuntimeException('The configured .env differs from the supplied file. Review it directly before proceeding.');
        }
        if (! is_file($path) || $existing != $incoming || $installedKey === '') {
            $key = $key ?: 'base64:'.base64_encode(random_bytes(32));
            $contents = preg_replace('/^[ \t]*(?:export[ \t]+)?APP_KEY[ \t]*=.*$/m', '', $source);
            $temporary = tempnam($root, '.lgu-env-');
            try {
                if (! chmod($temporary, 0600) || file_put_contents($temporary, 'APP_KEY='.$key."\n".$contents) === false
                    || ! rename($temporary, $path)) {
                    throw new RuntimeException('Could not write the instance environment.');
                }
            } finally {
                if (is_file($temporary)) {
                    unlink($temporary);
                }
            }
        }
    }

    $process = new Process([PHP_BINARY, 'artisan', 'lgu:bootstrap', ...$args], $root);
    $process->setTimeout(null);
    exit($process->run(fn ($type, $buffer) => fwrite($type === Process::ERR ? STDERR : STDOUT, $buffer)));
} catch (Throwable $exception) {
    fwrite(STDERR, ($exception instanceof RuntimeException && ! $exception instanceof ExceptionInterface)
        ? $exception->getMessage()."\n" : "Could not read or apply the bootstrap environment.\n");
    exit(1);
}
