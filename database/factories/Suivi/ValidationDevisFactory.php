<?php

namespace Database\Factories\Suivi;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Core\Models\Devis;
use Modules\Core\Models\Filiale;
use Modules\Suivi\Models\ValidationDevis;

/**
 * @extends Factory<ValidationDevis>
 */
class ValidationDevisFactory extends Factory
{
    protected $model = ValidationDevis::class;

    public function definition(): array
    {
        return [
            'filiale_id' => Filiale::factory(),
            'devis_id' => Devis::factory(),
            'valideur_id' => null,
            'niveau' => 1,
            'decision' => 'en_attente',
            'commentaire' => null,
            'motif_declenchement' => 'total_superieur_au_seuil_1',
            'decide_at' => null,
        ];
    }
}
