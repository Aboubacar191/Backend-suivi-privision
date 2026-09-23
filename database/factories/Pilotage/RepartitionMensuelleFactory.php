<?php

namespace Database\Factories\Pilotage;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Core\Models\Filiale;
use Modules\Pilotage\Models\JeuHypotheses;
use Modules\Pilotage\Models\RepartitionMensuelle;

/**
 * @extends Factory<RepartitionMensuelle>
 */
class RepartitionMensuelleFactory extends Factory
{
    protected $model = RepartitionMensuelle::class;

    public function definition(): array
    {
        return [
            'filiale_id' => Filiale::factory(),
            'jeu_id' => JeuHypotheses::factory(),
            'mois' => now()->startOfMonth()->toDateString(),
            'poids' => '0.0833',
        ];
    }
}
