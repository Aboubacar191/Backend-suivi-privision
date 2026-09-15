<?php

namespace Database\Factories\Core;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Core\Models\CategorieSolution;
use Modules\Core\Models\Filiale;

/**
 * @extends Factory<CategorieSolution>
 */
class CategorieSolutionFactory extends Factory
{
    protected $model = CategorieSolution::class;

    public function definition(): array
    {
        return [
            'filiale_id' => Filiale::factory(),
            'libelle' => $this->faker->unique()->words(2, true),
            'ordre' => 0,
            'actif' => true,
        ];
    }
}
