<?php

namespace Database\Factories\Suivi;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Core\Models\Devis;
use Modules\Core\Models\Filiale;
use Modules\Suivi\Models\LigneDevis;

/**
 * @extends Factory<LigneDevis>
 */
class LigneDevisFactory extends Factory
{
    protected $model = LigneDevis::class;

    public function definition(): array
    {
        return [
            'filiale_id' => Filiale::factory(),
            'devis_id' => Devis::factory(),
            'article_id' => null,
            'section' => null,
            'designation' => $this->faker->words(3, true),
            'quantite' => '1.00',
            'prix_unitaire_ht' => $this->faker->numberBetween(10000, 1000000), // FCFA entier
            'remise_pct' => '0.00',
            'taux_tva' => '18.00',
            'total_ht' => 0,
            'ordre' => 0,
        ];
    }
}
