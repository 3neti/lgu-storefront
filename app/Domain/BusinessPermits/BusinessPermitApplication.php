<?php

namespace App\Domain\BusinessPermits;

use Database\Factories\BusinessPermitApplicationFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class BusinessPermitApplication extends Model
{
    /** @use HasFactory<BusinessPermitApplicationFactory> */
    use HasFactory;

    protected static function newFactory(): BusinessPermitApplicationFactory
    {
        return BusinessPermitApplicationFactory::new();
    }

    protected function casts(): array
    {
        return ['status' => ApplicationStatus::class];
    }

    protected $fillable = [
        'business_name', 'owner_name', 'business_address', 'nature_of_business', 'contact_number',
    ];
}
