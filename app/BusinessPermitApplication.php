<?php

namespace App;

use Database\Factories\BusinessPermitApplicationFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class BusinessPermitApplication extends Model
{
    /** @use HasFactory<BusinessPermitApplicationFactory> */
    use HasFactory;

    protected $fillable = [
        'business_name', 'owner_name', 'business_address', 'nature_of_business', 'contact_number',
    ];
}
