<?php

namespace Modules\Pilotage\Http\Controllers\Concerns;

use Modules\Pilotage\Models\JeuHypotheses;
use Modules\Pilotage\Services\CycleVieJeuHypotheses;

/**
 * API-L6 — resolution du jeu d'hypotheses cible, partagee par
 * HypothesesController, CascadeController et SuiviPeriodeController.
 *
 * ARB-L6-10 (FIX-L6-08) : la resolution « jeu actif couvrant aujourd'hui »
 * est portee par Pilotage\Services\CycleVieJeuHypotheses::jeuActifCouvrant()
 * — ce trait DELEGUE au service au lieu de porter lui-meme la requete, pour
 * que l'invariant reste vrai quel que soit l'appelant du service, pas
 * seulement les trois controleurs qui utilisent ce trait.
 *
 * CHARGEMENT PAR ANTICIPATION de 'repartitionCommercial' et 'valideur' : la
 * Policy (JeuHypothesesPolicy::view()) lit repartitionCommercial EN MEMOIRE,
 * sans emettre de requete (ARCHI-L6 standards.forme_imposee_des_policies_commerciales),
 * et 'valideur' est necessaire pour rendre JeuHypothesesResource sans N+1.
 */
trait ResoutJeuHypotheses
{
    protected function resoudreJeuAvecId(int $id): JeuHypotheses
    {
        return JeuHypotheses::with(['repartitionCommercial', 'valideur'])->findOrFail($id);
    }

    /**
     * jeu_id FOURNI : resolution PAR IDENTIFIANT, sous Global Scope — hors
     * du perimetre commercial de l'appelant ou inexistant, 404 (invariant 2
     * d'API-L6, la Policy n'est jamais atteinte).
     *
     * jeu_id ABSENT : delegue a CycleVieJeuHypotheses::jeuActifCouvrant()
     * (ARB-L6-10), qui resout DETERMINISTIQUEMENT le jeu 'actif' de la
     * filiale de contexte couvrant la date du jour, bornes incluses (memes
     * bornes fermees que ex_jeu_hypotheses_periode_active, ADR-L6-02).
     * Aucun jeu : 409 'aucun_jeu_actif' — on ne suppose pas un objectif.
     */
    protected function resoudreJeuPourLecture(CycleVieJeuHypotheses $cycleVie, ?int $jeuId): JeuHypotheses
    {
        if ($jeuId !== null) {
            return $this->resoudreJeuAvecId($jeuId);
        }

        return $cycleVie->jeuActifCouvrant();
    }
}
