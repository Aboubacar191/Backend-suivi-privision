<?php

namespace Modules\Suivi\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * API-L7 components.schemas.FicheCommercialeSuivi — GET /suivi/tableaux-de-
 * bord/commercial/fiche (mission BI commercial, 14/10/2026, decision
 * utilisateur explicite). $resource ATTENDU : le tableau construit par
 * Modules\Suivi\Services\TableauDeBord::ficheCommerciale(), deja a la forme
 * exacte du contrat — MEME PATRON que TableauBordCommercialSuiviResource/
 * FrequenceActivitesCommercialResource (pass-through sans transformation,
 * CLAUDE.md § « toute sortie passe par une Resource », LISTE BLANCHE
 * EXPLICITE : aucune entite Eloquent brute n'y transite, cette classe est
 * le SEUL point de sortie HTTP).
 *
 * ADDENDUM (champ additif 'frequence_hebdomadaire', graphique « Frequence
 * d'activite par semaine », decision utilisateur explicite, 14/10/2026,
 * contrat API-L7 version 1.5.0) : MEME PATRON PASS-THROUGH, AUCUNE
 * TRANSFORMATION — la liste de dix semaines deja zero-remplie par
 * Modules\Suivi\Services\TableauDeBord::frequenceHebdomadaire() est publiee
 * telle quelle.
 */
class FicheCommercialeSuiviResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'commercial' => $this->resource['commercial'],
            'equipe' => $this->resource['equipe'],
            'filiale' => $this->resource['filiale'],
            'responsable' => $this->resource['responsable'],
            'comptes_actifs' => $this->resource['comptes_actifs'],
            'pistes_actives' => $this->resource['pistes_actives'],
            'devis_emis' => $this->resource['devis_emis'],
            'regularite_semaines' => $this->resource['regularite_semaines'],
            'tendance' => $this->resource['tendance'],
            'frequence_hebdomadaire' => $this->resource['frequence_hebdomadaire'],
            'kpis' => $this->resource['kpis'],
            'evolution_30_jours' => $this->resource['evolution_30_jours'],
            'transformation_6_mois' => $this->resource['transformation_6_mois'],
            'devis_emis_par_mois' => $this->resource['devis_emis_par_mois'],
            'dernieres_activites' => $this->resource['dernieres_activites'],
            'pistes_en_cours' => $this->resource['pistes_en_cours'],
        ];
    }
}
