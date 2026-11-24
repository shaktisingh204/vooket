<?php

namespace Database\Factories;

use App\Models\Country;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Country>
 */
class CountryFactory extends Factory
{
    protected $model = Country::class;

    public function definition(): array
    {
        return [
            'name' => 'India',
            'code' => 'IN',
            'phone_code' => '+91',
            'currency' => 'INR',
            'is_active' => true,
        ];
    }
}
