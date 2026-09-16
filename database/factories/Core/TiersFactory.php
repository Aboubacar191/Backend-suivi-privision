<?php

namespace Database\Factories\Core;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Tiers;

/**
 * @extends Factory<Tiers>
 */
class TiersFactory extends Factory
{
    protected $model = Tiers::class;

    public function definition(): array
    {
        return [
            'filiale_id' => Filiale::factory(),
            'raison_sociale' => $this->faker->unique()->company(),
            'statut' => 'prospect',
            'complete_pct' => 0,
        ];
    }

    public function client(): static
    {
        return $this->state(fn (array $attributes): array => [
            'statut' => 'client',
            'converti_at' => now()->toDateString(),
        ]);
    }

    public function archive(): static
    {
        return $this->state(fn (array $attributes): array => ['statut' => 'archive']);
    }
}
