<?php

namespace Modules\Suivi\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * API-L7 components.schemas.TableauBordGroupeSuivi (EF-12.3). $resource
 * ATTENDU : le tableau construit par Modules\Suivi\Services\TableauDeBord::
 * groupe(), deja a la forme exacte du contrat — cette classe est le SEUL
 * point de sortie HTTP (CLAUDE.md § 2 : toute sortie passe par une
 * Resource), aucune entite Eloquent brute n'y transite.
 *
 * ADDENDUM (mission BACKEND-suivi, 13/10/2026, ecran groupe) —
 * 'evolution_mensuelle' AJOUTE, ADDITIVEMENT : une LISTE de
 * MoisEvolutionDevis (API-L7, schema deja existant), TELLE QUE rendue par
 * TableauDeBord::groupe(). par_filiale porte deja les quatre champs
 * supplementaires (commerciaux, portefeuille, actions_en_retard,
 * nouveaux_clients) : AUCUN CHANGEMENT ICI pour eux, ce tableau transite
 * sans transformation depuis le service.
 *
 * ADDENDUM (mission BI dirigeant_groupe, 15/10/2026, decision utilisateur
 * explicite, docs/decisions.md) — 'pistes_a_fort_enjeu' AJOUTE,
 * ADDITIVEMENT : une LISTE de PisteTableauBordResume (API-L7, schema deja
 * existant, reutilise sans modification), TELLE QUE rendue par
 * TableauDeBord::pistesAFortEnjeuGroupe().
 */
class TableauDeBordGroupeResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'devise_consolidation' => $this->resource['devise_consolidation'],
            'periode' => $this->resource['periode'],
            'filiales_retenues' => $this->resource['filiales_retenues'],
            'totaux' => $this->resource['totaux'],
            'par_filiale' => $this->resource['par_filiale'],
            'evolution_mensuelle' => $this->resource['evolution_mensuelle'],
            'pistes_a_fort_enjeu' => $this->resource['pistes_a_fort_enjeu'],
        ];
    }
}
