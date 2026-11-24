<?php

namespace Database\Factories;

use App\Models\ZoneServiceClosure;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Pass the zone explicitly: `ZoneServiceClosure::factory()->for($zone)`.
 *
 * @extends Factory<ZoneServiceClosure>
 */
class ZoneServiceClosureFactory extends Factory
{
    protected $model = ZoneServiceClosure::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'service' => 'food',
            'reason_code' => 'festival',
            'reason_label' => 'Festival',
            'message' => null,
            'closed_at' => now(),
            'reopens_at' => now()->addHours(4),
        ];
    }

    public function service(string $service): static
    {
        return $this->state(fn () => ['service' => $service]);
    }

    public function untilFurtherNotice(): static
    {
        return $this->state(fn () => ['reopens_at' => null]);
    }

    public function reopened(): static
    {
        return $this->state(fn () => [
            'reopened_at' => now()->subMinute(),
            'reopen_type' => ZoneServiceClosure::REOPEN_MANUAL,
        ]);
    }
}
