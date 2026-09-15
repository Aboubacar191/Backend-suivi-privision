<?php

namespace Database\Factories\Core;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\FonctionDecisionnelle;

/**
 * @extends Factory<FonctionDecisionnelle>
 */
class FonctionDecisionnelleFactory extends Factory
{
    protected $model = FonctionDecisionnelle::class;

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
