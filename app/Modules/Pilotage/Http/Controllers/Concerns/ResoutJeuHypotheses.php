<?php

namespace Modules\Pilotage\Http\Controllers\Concerns;

use Illuminate\Support\Carbon;
use Modules\Core\Exceptions\ConflitDonnees;
use Modules\Pilotage\Models\JeuHypotheses;

/**
 * API-L6 — resolution du jeu d'hypotheses cible, partagee par
 * HypothesesController, CascadeController et SuiviPeriodeController.
 *
 * GAP DE LIVRAISON SIGNALE AU RAPPORT (mission L6c) : ARB-L6-10 assigne la
 * resolution « jeu actif couvrant aujourd'hui » a une methode NOMMEE
 * Pilotage\Services\CycleVieJeuHypotheses::jeuActifCouvrant(), qu'aucun
 * fichier ne porte au 23/09/2026 (verifie par grep avant redaction). La
 * mission L6c place « les services de L6, livres, a utiliser tels quels »
 * HORS PERIMETRE : cette resolution est donc portee ICI, dans la couche
 * HTTP, plutot que d'ajouter une methode a un fichier hors perimetre. Le
 * geste — chercher un jeu 'actif' de la filiale de contexte, sinon lever un
 * conflit nomme — reproduit fidelement ARB-L6-10 ; seul l'EMPLACEMENT
 * diverge du contrat. A remonter au tech-lead pour relocalisation eventuelle
 * dans CycleVieJeuHypotheses lors d'une prochaine mission service.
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
     * jeu_id ABSENT : resolution DETERMINISTE du jeu 'actif' de la filiale
     * de contexte couvrant la date du jour, bornes incluses (memes bornes
     * fermees que ex_jeu_hypotheses_periode_active, ADR-L6-02). Aucun jeu :
     * 409 'aucun_jeu_actif' — on ne suppose pas un objectif.
     */
    protected function resoudreJeuPourLecture(?int $jeuId): JeuHypotheses
    {
        if ($jeuId !== null) {
            return $this->resoudreJeuAvecId($jeuId);
        }

        $aujourdHui = Carbon::now()->toDateString();

        $jeu = JeuHypotheses::with(['repartitionCommercial', 'valideur'])
            ->where('statut', 'actif')
            ->where('date_debut', '<=', $aujourdHui)
            ->where('date_fin', '>=', $aujourdHui)
            ->first();

        if ($jeu === null) {
            throw new ConflitDonnees(
                'aucun_jeu_actif',
                "Aucun jeu d'hypotheses actif ne couvre la date du jour pour cette filiale (RG-P14)."
            );
        }

        return $jeu;
    }
}
