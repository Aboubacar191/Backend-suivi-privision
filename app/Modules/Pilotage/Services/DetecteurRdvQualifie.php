<?php

namespace Modules\Pilotage\Services;

use Modules\Core\Models\Activite;
use Modules\Core\Models\Devis;

/**
 * RG-P12 — docs/calculs.md § 3. RDV qualifie = activite dont le TYPE porte
 * `compte_rdv` ET dont la date est POSTERIEURE a la date d'emission du
 * PREMIER devis emis de la piste. Aucun devis emis -> false.
 *
 * Fonction pure sur des donnees de core (core.activite, core.type_activite,
 * core.devis) : ne persiste rien, aucune saisie n'est demandee au
 * commercial, la detection est DEDUITE. Consommee par l'ecouteur
 * Pilotage\Listeners\EvaluerRdvQualifie (mission separee).
 */
final class DetecteurRdvQualifie
{
    /**
     * RG-P12 — docs/calculs.md § 3, reproduit tel quel :
     *   type = type_activite(activite)
     *   si non type.compte_rdv       -> false
     *   premierDevis = premier devis EMIS de la piste (date_emission non nulle)
     *   si absent                    -> false
     *   retour activite.date_heure > premierDevis.date_emission
     */
    public function estRdvQualifie(Activite $activite): bool
    {
        // ARCHI-L5 § modele_donnees « core.activite » : piste_id est
        // NULLABLE (prospection amont sans piste) — aucun RDV qualifiable
        // sans piste.
        if ($activite->piste_id === null) {
            return false;
        }

        if ($activite->typeActivite === null || $activite->typeActivite->compte_rdv !== true) {
            return false;
        }

        $premierDevisEmis = $this->premierDevisEmis($activite->piste_id);

        if ($premierDevisEmis === null || $premierDevisEmis->date_emission === null) {
            return false;
        }

        return $activite->date_heure->greaterThan($premierDevisEmis->date_emission);
    }

    /**
     * « Premier devis de la piste avec date_emission non nulle » —
     * docs/calculs.md § 3 : le devis emis le plus ANCIEN, jamais le brouillon
     * courant ni la derniere version.
     */
    private function premierDevisEmis(int $pisteId): ?Devis
    {
        return Devis::query()
            ->where('piste_id', $pisteId)
            ->whereNotNull('date_emission')
            ->orderBy('date_emission')
            ->orderBy('id')
            ->first();
    }
}
