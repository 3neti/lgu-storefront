<?php

namespace App\Domain\BusinessPermits;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Validation\ValidationException;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

final class WalkthroughScriptDrafts
{
    public function bundled(string $script): string
    {
        return File::get(base_path('tests/Fixtures/blank-store-commissioning/'.$script));
    }

    public function saved(Request $request, string $script): ?string
    {
        return $request->session()->get('walkthrough_scripts', [])[$script] ?? null;
    }

    public function save(Request $request, string $script, string $yaml): void
    {
        $drafts = $request->session()->get('walkthrough_scripts', []);
        $drafts[$script] = $yaml;
        $request->session()->put('walkthrough_scripts', $drafts);
    }

    public function validate(string $script, string $yaml): array
    {
        try {
            $definition = Yaml::parse($yaml, Yaml::PARSE_EXCEPTION_ON_ALIAS);
        } catch (ParseException $exception) {
            throw ValidationException::withMessages(['yaml' => $exception->getMessage()]);
        }

        [$shell, $flags] = PHP_OS_FAMILY === 'Darwin' ? ['/bin/zsh', '-lic'] : ['/bin/bash', '-lc'];
        $result = Process::path(base_path())->timeout(8)->input(json_encode($definition, JSON_THROW_ON_ERROR))->run([
            $shell, $flags, 'exec node tests/e2e-pw/validate-walkthrough-draft.cjs "$1"', 'walkthrough-validation', $script,
        ]);

        if (! $result->successful()) {
            throw ValidationException::withMessages(['yaml' => trim($result->errorOutput()) ?: 'The rehearsal script could not be validated.']);
        }

        return json_decode($result->output(), true, flags: JSON_THROW_ON_ERROR);
    }

    public function snapshot(string $yaml): string
    {
        $hash = hash('sha256', $yaml);
        $directory = storage_path('app/private/walkthrough-drafts');
        File::ensureDirectoryExists($directory, 0700);
        File::replace($directory.'/'.$hash.'.yaml', $yaml, 0600);

        return $hash;
    }
}
