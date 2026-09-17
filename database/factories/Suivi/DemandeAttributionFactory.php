<?php

namespace Database\Factories\Suivi;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Tiers;
use Modules\Core\Models\Utilisateur;
use Modules\Suivi\Models\DemandeAttribution;

/**
 * @extends Factory<DemandeAttribution>
 */
class DemandeAttributionFactory extends Factory
{
    protected $model = DemandeAttribution::class;

    public function definition(): array
    {
        return [
            'filiale_id' => Filiale::factory(),
            'tiers_id' => Tiers::factory(),
            'demandeur_id' => Utilisateur::factory(),
            'type' => 'attribution_compte',
            'role_demande' => null,
            'justification' => $this->faker->sentence(8),
            'statut' => 'en_attente',
        ];
    }
}
