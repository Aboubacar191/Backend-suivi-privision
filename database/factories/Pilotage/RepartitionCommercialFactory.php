<?php

namespace Database\Factories\Pilotage;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Utilisateur;
use Modules\Pilotage\Models\JeuHypotheses;
use Modules\Pilotage\Models\RepartitionCommercial;

/**
 * @extends Factory<RepartitionCommercial>
 */
class RepartitionCommercialFactory extends Factory
{
    protected $model = RepartitionCommercial::class;

    public function definition(): array
    {
        return [
            'filiale_id' => Filiale::factory(),
            'jeu_id' => JeuHypotheses::factory(),
            'utilisateur_id' => Utilisateur::factory(),
            'part' => '0.5000',
        ];
    }
}
