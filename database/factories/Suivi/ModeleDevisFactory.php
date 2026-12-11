<?php

namespace Database\Factories\Suivi;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Core\Models\Filiale;
use Modules\Suivi\Models\ModeleDevis;

/**
 * @extends Factory<ModeleDevis>
 */
class ModeleDevisFactory extends Factory
{
    protected $model = ModeleDevis::class;

    public function definition(): array
    {
        return [
            'filiale_id' => Filiale::factory(),
            'entete' => null,
            'pied' => null,
            'mentions_legales' => null,
            'logo_path' => null,
            'cachet_path' => null,
            'couleur_principale' => null,
            'intitule_document' => null,
            'cles_conditions_commerciales' => null,
            'libelles_colonnes' => null,
            'afficher_sous_totaux_sections' => true,
            'afficher_montant_lettres' => true,
            'afficher_signature_commercial' => true,
        ];
    }
}
