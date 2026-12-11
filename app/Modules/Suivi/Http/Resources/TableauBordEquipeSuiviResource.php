<?php

namespace Modules\Suivi\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * API-L7 components.schemas.TableauBordEquipeSuivi (EF-12.2). $resource
 * ATTENDU : le tableau construit par Modules\Suivi\Services\TableauDeBord::
 * equipe(), deja a la forme exacte du contrat.
 *
 * ADDENDUM (mission BACKEND-suivi, ecart maquette « Tableau de bord de
 * l'equipe » identifie le 12/10/2026) : CINQ CLES RACINE AJOUTEES
 * ADDITIVEMENT (pistes_par_statut, actions_en_retard,
 * comptes_non_travailles, comptes_non_travailles_liste,
 * conversions_en_attente) — AUCUNE CLE EXISTANTE N'EST RENOMMEE NI RETIREE.
 * activites_par_commercial et pistes_dormantes PORTENT DESORMAIS DES CHAMPS
 * SUPPLEMENTAIRES (portefeuille, actions_en_retard, pistes_actives,
 * devis_emis pour chaque ligne ; liste pour pistes_dormantes), DEJA PRESENTS
 * DANS LE TABLEAU CONSTRUIT PAR equipe() — cette Resource les RECOPIE TELS
 * QUELS, elle ne les calcule jamais.
 *
 * ADDENDUM (mission BI dirigeant_groupe, 14/10/2026, decision utilisateur
 * explicite, docs/decisions.md) : QUATRE CLES RACINE SUPPLEMENTAIRES
 * (nombre_equipes, pipeline_par_statut, pistes_a_fort_enjeu,
 * actions_en_retard_semaine_precedente) — MEME DOCTRINE, AUCUN CALCUL ICI.
 * activites_par_commercial[*] PORTE EN PLUS dynamique et taux_transformation,
 * DEJA PRESENTS DANS LE TABLEAU CONSTRUIT PAR equipe().
 * repartition_par_solution N'EST PAS EXPOSE (escalade, voir docs/decisions.md
 * et le rapport de livraison : core_piste_categorie_solution est une
 * relation many-to-many, aucune jointure fiable ne relie un devis a une
 * seule categorie sans double-compter son montant).
 *
 * ADDENDUM (2026-12-07, demande utilisateur « composition ») — CLE RACINE
 * SUPPLEMENTAIRE 'equipes' : liste des equipes ACTIVES de la filiale
 * entiere (id, libelle, responsable nullable), MEME DOCTRINE, AUCUN CALCUL
 * ICI. activites_par_commercial[*] PORTE EN PLUS 'equipe' (id, libelle,
 * nullable), DEJA PRESENT DANS LE TABLEAU CONSTRUIT PAR equipe().
 */
class TableauBordEquipeSuiviResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'equipe' => $this->resource['equipe'],
            'filiale' => $this->resource['filiale'],
            'periode' => $this->resource['periode'],
            'activites_par_commercial' => $this->resource['activites_par_commercial'],
            'activites_total' => $this->resource['activites_total'],
            'devis_emis' => $this->resource['devis_emis'],
            'pistes_dormantes' => $this->resource['pistes_dormantes'],
            'pistes_par_statut' => $this->resource['pistes_par_statut'],
            'actions_en_retard' => $this->resource['actions_en_retard'],
            'comptes_non_travailles' => $this->resource['comptes_non_travailles'],
            'comptes_non_travailles_liste' => $this->resource['comptes_non_travailles_liste'],
            'conversions_en_attente' => $this->resource['conversions_en_attente'],
            'nombre_equipes' => $this->resource['nombre_equipes'],
            'equipes' => $this->resource['equipes'],
            'pipeline_par_statut' => $this->resource['pipeline_par_statut'],
            'pistes_a_fort_enjeu' => $this->resource['pistes_a_fort_enjeu'],
            'actions_en_retard_semaine_precedente' => $this->resource['actions_en_retard_semaine_precedente'],
        ];
    }
}
