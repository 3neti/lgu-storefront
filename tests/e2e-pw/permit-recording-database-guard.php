<?php

function isPermitRecordingDatabase(string $driver, string $database): bool
{
    return match ($driver) {
        'mysql', 'pgsql' => preg_match('/\Algu_recording_[a-f0-9]{12}\z/', $database) === 1,
        'sqlite' => preg_match('#\A/(?:private/)?tmp/lgu-sqlite-recording\.[a-zA-Z0-9]{8}/lgu_recording_[a-f0-9]{12}\.sqlite\z#', $database) === 1,
        default => false,
    };
}
