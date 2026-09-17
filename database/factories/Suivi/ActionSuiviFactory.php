<?php

namespace Database\Factories\Suivi;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Piste;
use Modules\Core\Models\Utilisateur;
use Modules\Suivi\Models\ActionSuivi;

/**
 * @extends Factory<ActionSuivi>
 */
class ActionSuiviFactory extends Factory
{
    protected $model = ActionSuivi::class;

    public function definition(): array
    {
        return [
            'filiale_id' => Filiale::factory(),
            'piste_id' => Piste::factory(),
            'affectation_id' => null,
            'libelle' => $this->faker->sentence(4),
            'responsable_id' => Utilisateur::factory(),
            'echeance' => $this->faker->dateTimeBetween('+1 day', '+3 months')->format('Y-m-d'),
            'priorite' => 'normale',
            'statut' => 'a_faire',
            'nb_reports' => 0,
        ];
    }
}
