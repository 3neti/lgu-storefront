<?php

namespace App\Domain\BusinessPermits;

use Illuminate\Database\ConnectionInterface;

class OfficeAuthority
{
    public function __construct(private ConnectionInterface $database) {}

    public function isActiveMember(string $municipalityKey, int $officeId, int $adminId): bool
    {
        return $this->database->table('permit_office_memberships as memberships')
            ->join('permit_offices as offices', 'offices.id', '=', 'memberships.office_id')
            ->join('admins', 'admins.id', '=', 'memberships.admin_id')
            ->where('offices.id', $officeId)
            ->where('offices.municipality_key', $municipalityKey)
            ->where('memberships.admin_id', $adminId)
            ->where('memberships.active', true)
            ->where('offices.active', true)
            ->where('admins.status', true)
            ->exists();
    }
}
