<?php

namespace App\Console\Commands;

use App\Domain\BusinessPermits\PilotActivation;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;

class ServePermitWalkthrough extends Command
{
    protected $signature = 'permits:walkthrough';

    protected $description = 'Serve the simulated permit walkthrough in a disposable SQLite store';

    public function handle(PilotActivation $pilot): int
    {
        if (! app()->environment('local') || config('services.x_change_qr.enabled') || $pilot->current()) {
            $this->error('The walkthrough requires a local environment with the live pilot and live QR Ph off.');

            return self::FAILURE;
        }

        File::ensureDirectoryExists(storage_path('app/private'), 0700);
        $lock = fopen(storage_path('app/walkthrough-companion.lock'), 'c');
        if ($lock === false) {
            $this->error('Could not open the Walkthrough Companion lock.');

            return self::FAILURE;
        }

        try {
            if (! flock($lock, LOCK_EX | LOCK_NB)) {
                $this->info('The Walkthrough Companion is already running.');

                return self::SUCCESS;
            }

            $viewer = Process::path(base_path())
                ->env(['PERMIT_COMPANION_DISCOVERY_FILE' => storage_path('app/private/walkthrough-viewer-url')])
                ->forever()
                ->start(['bash', base_path('bin/lgu-permit-walkthrough'), 'browser'], fn ($type, $output) => $this->output->write($output));

            if (extension_loaded('pcntl')) {
                $this->trap([SIGINT, SIGTERM], function (int $signal) use ($viewer): void {
                    if ($viewer->running()) {
                        $viewer->signal($signal);
                    }
                });
            }

            return $viewer->wait()->exitCode();
        } finally {
            fclose($lock);
        }
    }
}
