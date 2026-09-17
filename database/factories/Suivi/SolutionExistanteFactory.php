<?php

namespace Database\Factories\Suivi;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Core\Models\CategorieSolution;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Tiers;
use Modules\Suivi\Models\SolutionExistante;

/**
 * @extends Factory<SolutionExistante>
 */
class SolutionExistanteFactory extends Factory
{
    protected $model = SolutionExistante::class;

    public function definition(): array
    {
        return [
            'filiale_id' => Filiale::factory(),
            'tiers_id' => Tiers::factory(),
            'categorie_solution_id' => CategorieSolution::factory(),
            'detail' => $this->faker->sentence(5),
            'date_acquisition' => $this->faker->dateTimeBetween('-3 years', 'now')->format('Y-m-d'),
            'fournisseur' => $this->faker->company(),
        ];
    }
}
