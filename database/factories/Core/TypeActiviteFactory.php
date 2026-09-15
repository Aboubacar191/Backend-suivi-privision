<?php

namespace Database\Factories\Core;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\TypeActivite;

/**
 * @extends Factory<TypeActivite>
 */
class TypeActiviteFactory extends Factory
{
    protected $model = TypeActivite::class;

    public function definition(): array
    {
        return [
            'filiale_id' => Filiale::factory(),
            'libelle' => $this->faker->unique()->words(2, true),
            'ordre' => 0,
            'compte_rdv' => false,
            'actif' => true,
        ];
    }
}
