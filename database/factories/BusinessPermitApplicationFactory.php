<?php

namespace Database\Factories;

use App\Domain\BusinessPermits\BusinessPermitApplication;
use Illuminate\Database\Eloquent\Factories\Factory;
use Webkul\Customer\Models\Customer;

/** @extends Factory<BusinessPermitApplication> */
class BusinessPermitApplicationFactory extends Factory
{
    protected $model = BusinessPermitApplication::class;

    public function definition(): array
    {
        return [
            'customer_id' => Customer::factory(),
            'fee_sku' => 'MAYOR-EXAMPLE',
            'fee_name' => 'Mayor’s Permit Fee — Example classification',
            'business_name' => fake()->company(),
            'owner_name' => fake()->name(),
            'business_address' => fake()->address(),
            'nature_of_business' => 'Retail',
            'contact_number' => fake()->phoneNumber(),
        ];
    }
}
