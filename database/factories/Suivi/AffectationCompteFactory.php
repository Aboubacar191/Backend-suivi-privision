<?php

namespace Database\Factories\Suivi;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Tiers;
use Modules\Core\Models\Utilisateur;
use Modules\Suivi\Models\AffectationCompte;

/**
 * @extends Factory<AffectationCompte>
 */
class AffectationCompteFactory extends Factory
{
    protected $model = AffectationCompte::class;

    public function definition(): array
    {
        return [
            'filiale_id' => Filiale::factory(),
            'tiers_id' => Tiers::factory(),
            'commercial_id' => Utilisateur::factory(),
            'affecte_par' => Utilisateur::factory(),
            'objectif' => $this->faker->sentence(6),
            'montant_potentiel' => $this->faker->numberBetween(500_000, 50_000_000),
            'echeance' => $this->faker->dateTimeBetween('+1 week', '+6 months')->format('Y-m-d'),
            'priorite' => 'normale',
            'statut' => 'affectee',
        ];
    }
}
