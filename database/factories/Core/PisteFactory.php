<?php

namespace Database\Factories\Core;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Core\Models\AffectationPiste;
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

    /**
     * BUG-L4-FIX — en production, piste.porteur_id n'est jamais renseigne
     * sans une ligne core_affectation_piste role='porteur' date_fin=null
     * active : Core\Services\AffectationPiste::definirPorteur() ecrit les
     * deux dans la meme transaction (CONTRAINTE_PORTEUR_UNIQUE, uq_affecta
     * tion_piste_porteur). Sans cette ligne, Piste::releveDeLequipe() et
     * ::estCoCommercial() — derivees des affectations ACTIVES, jamais de la
     * colonne denormalisee (ADR-L0-11) — renvoient toujours false : etat
     * impossible en production que la factory fabriquait par defaut.
     */
    public function configure(): static
    {
        return $this->afterCreating(function (Piste $piste): void {
            if ($piste->porteur_id === null) {
                return;
            }

            $existeDejaUnPorteurActif = AffectationPiste::query()
                ->where('piste_id', $piste->getKey())
                ->where('role', 'porteur')
                ->whereNull('date_fin')
                ->exists();

            if ($existeDejaUnPorteurActif) {
                return;
            }

            AffectationPiste::query()->create([
                'filiale_id' => $piste->filiale_id,
                'piste_id' => $piste->getKey(),
                'utilisateur_id' => $piste->porteur_id,
                'role' => 'porteur',
                'date_debut' => now()->toDateString(),
                'date_fin' => null,
                'attribue_par' => $piste->porteur_id,
                'created_by' => $piste->created_by ?? $piste->porteur_id,
                'updated_by' => $piste->updated_by ?? $piste->porteur_id,
            ]);
        });
    }
}
