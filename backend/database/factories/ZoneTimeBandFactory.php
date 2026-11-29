<?php

namespace Database\Factories;

use App\Models\ZoneTimeBand;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Pass the zone explicitly: `ZoneTimeBand::factory()->for($zone)`.
 *
 * @extends Factory<ZoneTimeBand>
 */
class ZoneTimeBandFactory extends Factory
{
    protected $model = ZoneTimeBand::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'service' => 'food',
            'day_of_week' => null,
            'starts_at' => '16:30:00',
            'ends_at' => '17:30:00',
            'radius_km' => 7.00,
            'cod_enabled' => false,
            'online_enabled' => true,
            'label' => 'Online-only shrink band',
            'priority' => 100,
            'is_active' => true,
        ];
    }

    public function covering(string $startsAt, string $endsAt): static
    {
        return $this->state(fn () => [
            'starts_at' => $startsAt,
            'ends_at' => $endsAt,
        ]);
    }

    public function service(string $service): static
    {
        return $this->state(fn () => ['service' => $service]);
    }

    public function codBlocked(): static
    {
        return $this->state(fn () => ['cod_enabled' => false]);
    }

    public function onlineBlocked(): static
    {
        return $this->state(fn () => ['online_enabled' => false]);
    }
}
