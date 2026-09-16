<?php

namespace Database\Factories\Core;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Piste;
use Modules\Core\Models\Tiers;
use Modules\Core\Models\Utilisateur;

/**
 * @extends Factory<Piste>
 */
class PisteFactory extends Factory
{
    protected $model = Piste::class;

    public function definition(): array
    {
        return [
            'filiale_id' => Filiale::factory(),
            'tiers_id' => Tiers::factory(),
            'intitule' => $this->faker->sentence(4),
            'statut' => 'qualification',
            'concurrence' => 'inconnu',
            'porteur_id' => Utilisateur::factory(),
            'archive' => false,
        ];
    }
}
