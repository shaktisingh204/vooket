<?php

namespace Database\Factories;

use App\Models\ProductAvailabilityWindow;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Pass the product explicitly:
 * `ProductAvailabilityWindow::factory()->for($product)`.
 *
 * @extends Factory<ProductAvailabilityWindow>
 */
class ProductAvailabilityWindowFactory extends Factory
{
    protected $model = ProductAvailabilityWindow::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'type' => ProductAvailabilityWindow::TYPE_WEEKLY,
            'days_of_week' => [0], // Sundays
            'starts_at' => null,
            'ends_at' => null,
            'starts_on' => null,
            'ends_on' => null,
            'note' => null,
            'is_active' => true,
        ];
    }

    public function sundaysOnly(): static
    {
        return $this->state(fn () => [
            'type' => ProductAvailabilityWindow::TYPE_WEEKLY,
            'days_of_week' => [0],
        ]);
    }

    public function dateRange(string $startsOn, ?string $endsOn = null): static
    {
        return $this->state(fn () => [
            'type' => ProductAvailabilityWindow::TYPE_DATE_RANGE,
            'starts_on' => $startsOn,
            'ends_on' => $endsOn,
        ]);
    }
}
