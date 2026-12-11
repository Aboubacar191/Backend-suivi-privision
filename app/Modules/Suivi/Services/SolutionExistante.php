<?php

namespace Modules\Suivi\Services;

use Illuminate\Support\Facades\DB;
use Modules\Core\Models\Tiers;
use Modules\Core\Models\Utilisateur;
use Modules\Suivi\Models\SolutionExistante as SolutionExistanteModele;

/**
 * API-L3 tag Environnement, POST /suivi/tiers/{id}/environnement — mission
 * dev-backend du 07/10/2026. Meme patron que Modules\Core\Services\ServiceContact::creer
 * (« le tiers du chemin est la SEULE source de tiers_id/filiale_id, jamais du
 * corps »), applique ici a suivi_solution_existante.
 *
 * Aucune regle de doublon : plusieurs lignes peuvent porter la meme
 * categorie pour un meme tiers (ex. deux contrats de telephonie a des dates
 * differentes) — demande explicite de la mission, non une omission.
 */
class SolutionExistante
{
    /**
     * @param  array<string, mixed>  $donnees  categorie_solution_id (requis), detail, date_acquisition, fournisseur (facultatifs)
     */
    public function creer(Tiers $tiers, array $donnees, Utilisateur $auteur): SolutionExistanteModele
    {
        return DB::transaction(fn (): SolutionExistanteModele => SolutionExistanteModele::query()->create([
            ...$donnees,
            'filiale_id' => $tiers->filiale_id,
            'tiers_id' => $tiers->getKey(),
            'created_by' => $auteur->getKey(),
            'updated_by' => $auteur->getKey(),
        ]));
    }
}
