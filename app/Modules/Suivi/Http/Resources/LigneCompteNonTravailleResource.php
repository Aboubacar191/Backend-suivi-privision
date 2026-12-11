<?php

namespace Modules\Suivi\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Carbon;
use Modules\Core\Http\Resources\UtilisateurResumeResource;

/**
 * API-L3 components.schemas.LigneCompteNonTravaille — mission BACKEND-suivi
 * (ecart maquette 42 « Comptes non travailles », second tableau, 12/10/2026).
 * $resource est une ligne stdClass (colonnes aliasees) rendue par
 * Modules\Suivi\Services\ChargePortefeuille::requeteComptesNonTravailles(),
 * PAS un modele Eloquent — MEME PATRON que LigneChargePortefeuilleResource :
 * aucune entite brute en sortie (CLAUDE.md § 4), liste blanche stricte.
 *
 * AUCUN champ de relance/notification : cote donnees, cet endpoint ne fait
 * QUE lister (RG-28, EF-5.8). La reaffectation reste POST /suivi/
 * affectations/{id}/reaffecter (deja livre, inchange) ; aucun mecanisme de
 * relance n'existe dans ce projet pour un compte non travaille.
 */
class LigneCompteNonTravailleResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        // jours_sans_activite : derniere_activite_le SI le tiers a deja eu
        // au moins une activite (meme ancienne que le seuil, sinon la ligne
        // ne serait pas dans ce jeu), SINON affecte_depuis_le — un tiers
        // JAMAIS travaille est « sans activite » depuis qu'il est affecte,
        // pas depuis une date inexistante.
        $ligne = $this->resource;
        $referenceLe = $ligne->derniere_activite_le ?? $ligne->affecte_depuis_le;

        return [
            'affectation_id' => (int) $ligne->affectation_id,
            'tiers' => [
                'id' => (int) $ligne->tiers_id,
                'raison_sociale' => $ligne->tiers_raison_sociale,
            ],
            'titulaire' => new UtilisateurResumeResource((object) [
                'id' => (int) $ligne->commercial_id,
                'nom' => $ligne->commercial_nom,
                'prenom' => $ligne->commercial_prenom,
            ]),
            'affecte_depuis_le' => Carbon::parse($ligne->affecte_depuis_le)->toDateString(),
            'jours_sans_activite' => (int) Carbon::parse($referenceLe)->diffInDays(Carbon::now()),
        ];
    }
}
