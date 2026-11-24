<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Company;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Create companies inside a tenant context: BelongsToTenant fills tenant_id,
 * and row-level security rejects a row without one.
 *
 * @extends Factory<Company>
 */
class CompanyFactory extends Factory
{
    protected $model = Company::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => fake()->company(),
            'legal_name' => null,
            'gstin' => null,
            'state_code' => '27',
        ];
    }

    /**
     * A GSTIN in the right format for the company's state. The check
     * character isn't computed: the database checks the format only.
     */
    public function withGstin(?string $gstin = null): static
    {
        return $this->state(function (array $attributes) use ($gstin): array {
            $state = is_string($attributes['state_code'] ?? null) ? $attributes['state_code'] : '27';

            return [
                'gstin' => $gstin ?? $state
                    .strtoupper(fake()->lexify('?????'))
                    .fake()->numerify('####')
                    .strtoupper(fake()->lexify('?'))
                    .'1Z'
                    .strtoupper(fake()->bothify('#')),
            ];
        });
    }
}
