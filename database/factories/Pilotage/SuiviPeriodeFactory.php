<?php

namespace Database\Factories\Pilotage;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Core\Models\Filiale;
use Modules\Pilotage\Models\JeuHypotheses;
use Modules\Pilotage\Models\SuiviPeriode;

/**
 * @extends Factory<SuiviPeriode>
 */
class SuiviPeriodeFactory extends Factory
{
    protected $model = SuiviPeriode::class;

    public function definition(): array
    {
        return [
            'filiale_id' => Filiale::factory(),
            'jeu_id' => JeuHypotheses::factory(),
            'mois' => now()->startOfMonth()->toDateString(),
            'ca_signe' => 0,
            'affaires' => 0,
            'offres_emises' => 0,
            'rdv_effectues' => 0,
            'pistes_qualifiees' => 0,
            'pipeline_brut' => 0,
            'pipeline_pondere' => 0,
            'statut' => 'securise',
            'calcule_at' => now(),
        ];
    }

    public function vigilance(): static
    {
        return $this->state(fn (array $attributes): array => ['statut' => 'vigilance']);
    }

    public function risque(): static
    {
        return $this->state(fn (array $attributes): array => ['statut' => 'risque']);
    }
}
