<?php

namespace Database\Factories\Suivi;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\FonctionDecisionnelle;
use Modules\Core\Models\Tiers;
use Modules\Suivi\Models\SpectreDecision;

/**
 * @extends Factory<SpectreDecision>
 */
class SpectreDecisionFactory extends Factory
{
    protected $model = SpectreDecision::class;

    public function definition(): array
    {
        return [
            'filiale_id' => Filiale::factory(),
            'tiers_id' => Tiers::factory(),
            'fonction_decisionnelle_id' => FonctionDecisionnelle::factory(),
            'contact_id' => null,
            'poids' => $this->faker->numberBetween(0, 4),
        ];
    }
}
