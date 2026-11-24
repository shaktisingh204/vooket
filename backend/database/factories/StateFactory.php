<?php

namespace Database\Factories;

use App\Models\Country;
use App\Models\State;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<State>
 */
class StateFactory extends Factory
{
    protected $model = State::class;

    public function definition(): array
    {
        return [
            'country_id' => fn () => Country::query()->where('code', 'IN')->value('id') ?? Country::factory(),
            'name' => fake()->unique()->state(),
            'code' => null,
            'is_active' => true,
        ];
    }
}
