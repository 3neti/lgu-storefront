<?php

namespace App\Console\Commands;

use App\Domain\BusinessPermits\PermitWalkthroughAccess;
use App\Domain\BusinessPermits\PilotActivation;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Symfony\Component\Process\ExecutableFinder;

class ServePermitWalkthrough extends Command
{
    protected $signature = 'permits:walkthrough';

    protected $description = 'Serve the simulated permit walkthrough in a disposable SQLite store';

    public function handle(PilotActivation $pilot): int
    {
        $hosted = PermitWalkthroughAccess::hosted();
        if ((! app()->environment('local') && ! $hosted) || config('services.x_change_qr.enabled') || $pilot->current()) {
            $this->error('Enable a rehearsal environment with the live pilot and live QR Ph off.');

            return self::FAILURE;
        }

        $chromium = config('permit-workflow.walkthrough_chromium');
        if ($hosted && ! app()->environment('local')) {
            $finder = new ExecutableFinder;
            $chromium ??= $finder->find('chromium') ?? $finder->find('chromium-browser') ?? $finder->find('google-chrome');
            if (! $chromium || ! is_executable($chromium)) {
                $this->error('Hosted walkthrough mode requires an installed Chromium executable.');

                return self::FAILURE;
            }
        }

        File::ensureDirectoryExists(storage_path('app/private'), 0700);
        $lock = fopen(storage_path('app/walkthrough-companion.lock'), 'c');
        if ($lock === false) {
            $this->error('Could not open the Walkthrough Companion lock.');

            return self::FAILURE;
        }

        $runtime = null;
        try {
            if (! flock($lock, LOCK_EX | LOCK_NB)) {
                $this->info('The Walkthrough Companion is already running.');

                return self::SUCCESS;
            }

            $command = ['bash', base_path('bin/lgu-permit-walkthrough'), 'browser'];
            $script = config('permit-workflow.walkthrough_script');
            if (! is_string($script) || ! preg_match('/\A[a-z][a-z0-9.-]*\.yaml\z/D', $script)
                || ! is_file(base_path('tests/Fixtures/blank-store-commissioning/'.$script))) {
                $this->error('Select a YAML script from the walkthrough fixture directory.');

                return self::FAILURE;
            }
            $draft = config('permit-workflow.walkthrough_draft');
            $draftFile = '';
            if ($draft) {
                if (! is_string($draft) || ! preg_match('/\A[a-f0-9]{64}\z/D', $draft)) {
                    $this->error('Invalid walkthrough draft identifier.');

                    return self::FAILURE;
                }
                $draftFile = storage_path('app/private/walkthrough-drafts/'.$draft.'.yaml');
                if (! is_file($draftFile) || ! hash_equals($draft, hash_file('sha256', $draftFile))) {
                    $this->error('The validated walkthrough draft is unavailable.');

                    return self::FAILURE;
                }
            }
            $discovery = storage_path('app/private/walkthrough-viewer-url');
            if ($hosted) {
                $runtime = '/tmp/lgu-hosted-walkthrough.'.bin2hex(random_bytes(12));
                if (! mkdir($runtime, 0700)) {
                    $this->error('Could not create private rehearsal storage.');

                    return self::FAILURE;
                }
                $command = [
                    'env', '-i', 'PATH='.(getenv('PATH') ?: '/usr/local/bin:/usr/bin:/bin'),
                    'APP_ENV=testing', 'XCHANGE_QR_ENABLED=false',
                    'PERMIT_WALKTHROUGH_HOSTED_ROOT='.$runtime,
                    'PERMIT_RECORDING_DIR='.$runtime.'/evidence',
                    'PERMIT_COMPANION_SCRIPT='.$script,
                    'PERMIT_COMPANION_SCRIPT_FILE='.$draftFile,
                    'PERMIT_COMPANION_DRAFT='.$draft,
                    'PERMIT_COMPANION_DISCOVERY_FILE='.$discovery,
                    'PERMIT_WALKTHROUGH_CHROMIUM='.($chromium ?: ''),
                    ...$command,
                ];
            }

            $viewer = Process::path(base_path())
                ->env([
                    'PERMIT_COMPANION_DISCOVERY_FILE' => $discovery, 'PERMIT_COMPANION_SCRIPT' => $script,
                    'PERMIT_COMPANION_SCRIPT_FILE' => $draftFile, 'PERMIT_COMPANION_DRAFT' => $draft ?? '',
                ])
                ->forever()
                ->start($command, fn ($type, $output) => $this->output->write($output));

            if (extension_loaded('pcntl')) {
                $this->trap([SIGINT, SIGTERM], function (int $signal) use ($viewer): void {
                    if ($viewer->running()) {
                        $viewer->signal($signal);
                    }
                });
            }

            return $viewer->wait()->exitCode();
        } finally {
            if ($runtime !== null) {
                File::deleteDirectory($runtime);
            }
            fclose($lock);
        }
    }
}
