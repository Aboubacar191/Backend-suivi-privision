<?php

namespace Database\Factories\Core;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Groupe;

/**
 * @extends Factory<Filiale>
 */
class FilialeFactory extends Factory
{
    protected $model = Filiale::class;

    public function definition(): array
    {
        return [
            'groupe_id' => Groupe::factory(),
            'code' => strtoupper($this->faker->unique()->lexify('???')).$this->faker->unique()->numerify('##'),
            'raison_sociale' => $this->faker->company(),
            'pays' => 'CI',
            'ville' => null,
            'devise' => 'XOF',
            'rccm' => null,
            'compte_contribuable' => null,
            'adresse' => $this->faker->address(),
            'telephone' => null,
            'email' => null,
            'logo_path' => null,
            'actif' => true,
        ];
    }
}
