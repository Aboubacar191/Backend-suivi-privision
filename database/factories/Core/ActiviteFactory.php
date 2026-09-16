<?php

namespace Database\Factories\Core;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Core\Models\Activite;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Tiers;
use Modules\Core\Models\TypeActivite;
use Modules\Core\Models\Utilisateur;

/**
 * @extends Factory<Activite>
 */
class ActiviteFactory extends Factory
{
    protected $model = Activite::class;

    public function definition(): array
    {
        return [
            'filiale_id' => Filiale::factory(),
            'piste_id' => null,
            'tiers_id' => Tiers::factory(),
            'type_activite_id' => TypeActivite::factory(),
            'date_heure' => now()->subDay(),
            'objet' => $this->faker->sentence(3),
            'auteur_id' => Utilisateur::factory(),
        ];
    }
}
