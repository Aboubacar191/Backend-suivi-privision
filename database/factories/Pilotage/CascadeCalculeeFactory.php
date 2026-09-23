<?php

namespace Database\Factories\Pilotage;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Core\Models\Filiale;
use Modules\Pilotage\Models\CascadeCalculee;
use Modules\Pilotage\Models\JeuHypotheses;

/**
 * @extends Factory<CascadeCalculee>
 */
class CascadeCalculeeFactory extends Factory
{
    protected $model = CascadeCalculee::class;

    /**
     * ligne_offre_id NULL PAR DEFAUT = LIGNE DE TOTAL (dictionnaire ligne
     * 595). Les valeurs par defaut reproduisent la ligne « Etudes » du jeu
     * de reference de docs/tests.md § 1 (35 % de 400 000 000, ticket
     * 25 000 000) : affaires 6, offres 24, pipeline 600 000 000, rdv 72,
     * pistes 48.
     */
    public function definition(): array
    {
        return [
            'filiale_id' => Filiale::factory(),
            'jeu_id' => JeuHypotheses::factory(),
            'ligne_offre_id' => null,
            'objectif_ligne' => 140_000_000,
            'affaires' => 6,
            'offres' => 24,
            'pipeline_requis' => 600_000_000,
            'rdv_requis' => 72,
            'pistes_requises' => 48,
            'calcule_at' => now(),
        ];
    }
}
