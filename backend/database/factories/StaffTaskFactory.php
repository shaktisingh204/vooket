<?php

namespace Database\Factories;

use App\Models\StaffTask;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<StaffTask>
 */
class StaffTaskFactory extends Factory
{
    protected $model = StaffTask::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'task_number' => 'TSK-'.Str::upper(Str::random(10)),
            'title' => fake()->sentence(4),
            'description' => fake()->sentence(),
            'priority' => 'medium',
            'status' => StaffTask::STATUS_PENDING,
            'assigned_to' => User::factory(),
            'due_at' => now()->addDay(),
            'time_spent_seconds' => 0,
        ];
    }
}
