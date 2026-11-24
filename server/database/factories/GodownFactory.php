<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Branch;
use App\Models\Godown;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Godown>
 */
class GodownFactory extends Factory
{
    protected $model = Godown::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'branch_id' => Branch::factory(),
            'name' => fake()->streetName(),
            'code' => strtoupper(fake()->unique()->bothify('GD-###')),
        ];
    }
}
