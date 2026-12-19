<?php

use Dotenv\Dotenv;
use Symfony\Component\Console\Helper\QuestionHelper;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\ConsoleOutput;
use Symfony\Component\Console\Question\Question;
use Symfony\Component\Process\Process;
use Symfony\Component\Yaml\Yaml;

$afterCreate = in_array('--after-create', $argv, true);
if ($afterCreate && getenv('LGU_LOCAL_SETUP') !== '1') {
    exit(0);
}

require dirname(__DIR__).'/vendor/autoload.php';

try {
    $root = getcwd();
    $project = is_file($root.'/composer.json') ? json_decode(file_get_contents($root.'/composer.json'), true, flags: JSON_THROW_ON_ERROR) : null;
    if (($project['name'] ?? null) !== '3neti/lgu-storefront' || ! is_file($root.'/bin/lgu-bootstrap.php')) {
        throw new RuntimeException('Run local setup from the LGU project directory.');
    }

    $existingPath = $root.'/.env';
    $scaffold = file_get_contents($root.'/.env.example');
    $existingSource = is_file($existingPath) ? file_get_contents($existingPath) : '';
    $defaults = Dotenv::parse($scaffold);
    $existing = Dotenv::parse($existingSource);
    unset($defaults['APP_KEY'], $existing['APP_KEY']);
    $configured = $existing !== [] && $existing != $defaults;

    $url = getopt('', ['url:', 'after-create'])['url'] ?? (getenv('LGU_LOCAL_SETUP_URL') ?: null);
    $url = rtrim($url ?? ($configured ? ($existing['APP_URL'] ?? '') : 'http://'.strtolower(basename($root)).'.test'), '/');
    if (! preg_match('#\Ahttps?://([a-z][a-z0-9-]{0,57})(?:\.[a-zA-Z0-9-]+)*(?::[0-9]+)?\z#', $url, $host)) {
        throw new RuntimeException('Supply a local site URL such as http://acme.test using --url.');
    }

    $directory = $root.'/storage/app/private/local-bootstrap';
    $database = $configured ? ($existing['DB_DATABASE'] ?? '') : $directory.'/acme.sqlite';
    if ($configured && (($existing['APP_ENV'] ?? null) !== 'local' || ($existing['DB_CONNECTION'] ?? null) !== 'sqlite'
        || ($existing['APP_CURRENCY'] ?? null) !== 'PHP' || rtrim($existing['APP_URL'] ?? '', '/') !== $url
        || filled($existing['DB_URL'] ?? null) || filled($existing['DB_PREFIX'] ?? null)
        || filter_var($existing['XCHANGE_QR_ENABLED'] ?? false, FILTER_VALIDATE_BOOL)
        || filter_var($existing['PERMIT_LOCAL_SIMULATION'] ?? false, FILTER_VALIDATE_BOOL)
        || ! str_starts_with($database, '/') || ! str_ends_with($database, '.sqlite'))) {
        throw new RuntimeException('This project already has different database, site, or payment settings. Use its original bootstrap manifest.');
    }

    $seeded = false;
    if (is_file($database)) {
        $pdo = new PDO('sqlite:'.$database);
        $owned = $pdo->query("select 1 from sqlite_master where type = 'table' and name = 'lgu_bootstrap_state'")->fetchColumn();
        $seeded = $owned && $pdo->query('select seeded_at from lgu_bootstrap_state where id = 1')->fetchColumn();
        $pdo = null;
    }

    $email = getenv('LGU_BOOTSTRAP_ADMIN_EMAIL') ?: 'admin@'.parse_url($url, PHP_URL_HOST);
    $password = getenv('LGU_BOOTSTRAP_ADMIN_PASSWORD') ?: '';
    if (! $seeded && $password === '' && stream_isatty(STDIN) && getenv('COMPOSER_NO_INTERACTION') !== '1') {
        $question = (new Question("Choose the password for {$email} (at least 12 characters): "))->setHidden(true)->setHiddenFallback(false);
        $password = (string) (new QuestionHelper)->ask(new ArrayInput([]), new ConsoleOutput, $question);
    }
    if (! $seeded && (strlen($password) < 12 || strlen($password) > 72)) {
        throw new RuntimeException('Set LGU_BOOTSTRAP_ADMIN_PASSWORD to a unique password of 12 to 72 characters for first setup.');
    }

    umask(0077);
    if ((! is_dir($directory) && ! mkdir($directory, 0700, true)) || ! is_writable($directory)) {
        throw new RuntimeException('Could not prepare private storage for the SQLite database and manifest.');
    }
    $manifest = tempnam($directory, 'manifest-');
    $environment = tempnam($directory, 'environment-');
    try {
        if ($manifest === false || $environment === false) {
            throw new RuntimeException('Could not create private bootstrap inputs.');
        }
        $settings = [
            'APP_URL' => $url, 'APP_CURRENCY' => 'PHP', 'DB_CONNECTION' => 'sqlite',
            'DB_DATABASE' => $database, 'XCHANGE_QR_ENABLED' => 'false', 'PERMIT_LOCAL_SIMULATION' => 'false',
        ];
        $source = $configured ? $existingSource : preg_replace(
            '/^(?:'.implode('|', array_keys($settings)).'|DB_URL)=.*\R?/m',
            '',
            $scaffold,
        )."\n".implode("\n", array_map(
            static fn ($key, $value) => $key.'='.json_encode($value, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
            array_keys($settings),
            array_values($settings),
        ))."\n";
        if (file_put_contents($environment, $source) === false
            || file_put_contents($manifest, Yaml::dump(['key' => $host[1].'-local', 'url' => $url, 'database' => $database])) === false) {
            throw new RuntimeException('Could not write private bootstrap inputs.');
        }

        $frontendEnv = ['LGU_BOOTSTRAP_ADMIN_PASSWORD' => false];
        $commands = [
            [['npm', 'ci', '--include=dev'], $frontendEnv],
            [['npm', 'run', 'build:workflow-editor'], $frontendEnv],
            [[PHP_BINARY, 'bin/lgu-bootstrap.php', '--manifest='.$manifest, '--env-file='.$environment, '--no-interaction'],
                $settings + [
                    'APP_ENV' => 'local', 'APP_KEY' => false, 'DB_URL' => '', 'DB_PREFIX' => '',
                    'LGU_BOOTSTRAP_ADMIN_EMAIL' => $email, 'LGU_BOOTSTRAP_ADMIN_PASSWORD' => $password,
                ],
            ],
        ];
        foreach ($commands as [$command, $env]) {
            $process = new Process($command, $root, $env, timeout: null);
            $status = $process->run(static fn ($type, $output) => fwrite($type === Process::ERR ? STDERR : STDOUT, $output));
            if ($status !== 0) {
                throw new RuntimeException('Local setup stopped during '.implode(' ', array_slice($command, 0, 2)).'.');
            }
        }
    } finally {
        foreach ([$manifest, $environment] as $temporary) {
            if ($temporary !== false) {
                unlink($temporary);
            }
        }
    }
} catch (Throwable $exception) {
    fwrite(STDERR, $exception instanceof RuntimeException ? $exception->getMessage().PHP_EOL : "Could not prepare local SQLite setup.\n");
    exit(1);
}
