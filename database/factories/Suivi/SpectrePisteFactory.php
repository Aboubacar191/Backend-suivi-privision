<?php

namespace Database\Factories\Suivi;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\FonctionDecisionnelle;
use Modules\Core\Models\Piste;
use Modules\Suivi\Models\SpectrePiste;

/**
 * @extends Factory<SpectrePiste>
 */
class SpectrePisteFactory extends Factory
{
    protected $model = SpectrePiste::class;

    public function definition(): array
    {
        return [
            'filiale_id' => Filiale::factory(),
            'piste_id' => Piste::factory(),
            'fonction_decisionnelle_id' => FonctionDecisionnelle::factory(),
            'contact_id' => null,
            'poids' => $this->faker->numberBetween(0, 4),
        ];
    }
}
