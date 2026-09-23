<?php

namespace Database\Factories\Pilotage;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Utilisateur;
use Modules\Pilotage\Models\JeuHypotheses;

/**
 * @extends Factory<JeuHypotheses>
 */
class JeuHypothesesFactory extends Factory
{
    protected $model = JeuHypotheses::class;

    public function definition(): array
    {
        $debut = now()->startOfMonth();

        return [
            'filiale_id' => Filiale::factory(),
            'libelle' => 'Hypotheses '.$this->faker->unique()->numerify('####'),
            'date_debut' => $debut->toDateString(),
            'date_fin' => $debut->copy()->addMonths(11)->toDateString(),
            'objectif_ca' => 400_000_000,
            'taux_closing' => '0.2500',
            'taux_piste_offre' => '0.5000',
            'rdv_moyens_par_offre' => '3.0',
            'scenario' => 'median',
            'statut' => 'brouillon',
        ];
    }

    /**
     * EF-P6.5, RG-P14 — jeu VALIDE ET ACTIVE par le directeur general.
     */
    public function actif(): static
    {
        return $this->state(fn (array $attributes): array => [
            'statut' => 'actif',
            'valide_par' => Utilisateur::factory(),
            'valide_at' => now(),
        ]);
    }

    /**
     * EF-P6.5 — jeu soumis, en attente de la decision du directeur general.
     */
    public function enValidation(): static
    {
        return $this->state(fn (array $attributes): array => ['statut' => 'en_validation']);
    }

    /**
     * EF-P6.6 — jeu remplace par une revision plus recente.
     */
    public function archive(): static
    {
        return $this->state(fn (array $attributes): array => [
            'statut' => 'archive',
            'valide_par' => Utilisateur::factory(),
            'valide_at' => now(),
        ]);
    }
}
