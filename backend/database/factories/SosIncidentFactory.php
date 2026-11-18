<?php

namespace Database\Factories;

use App\Models\Ride;
use App\Models\SosIncident;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<SosIncident>
 */
class SosIncidentFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'ride_id' => fn (array $attributes) => Ride::create([
                'ride_number' => 'RD_'.Str::upper(Str::random(8)),
                'user_id' => $attributes['user_id'],
                'status' => 'IN_PROGRESS',
                'pickup_address' => fake()->streetAddress(),
                'pickup_latitude' => 26.9124,
                'pickup_longitude' => 75.7873,
                'destination_address' => fake()->streetAddress(),
                'destination_latitude' => 26.9490,
                'destination_longitude' => 75.8017,
                'estimated_fare' => 250,
            ])->id,
            'driver_id' => null,
            'ride_status' => 'IN_PROGRESS',
            'status' => SosIncident::STATUS_OPEN,
            'latitude' => 26.9124,
            'longitude' => 75.7873,
            'message' => null,
        ];
    }

    public function acknowledged(): static
    {
        return $this->state(fn () => [
            'status' => SosIncident::STATUS_ACKNOWLEDGED,
            'acknowledged_at' => now(),
        ]);
    }

    public function resolved(): static
    {
        return $this->state(fn () => [
            'status' => SosIncident::STATUS_RESOLVED,
            'acknowledged_at' => now(),
            'resolved_at' => now(),
        ]);
    }
}
