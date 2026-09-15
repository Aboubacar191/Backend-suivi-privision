<?php

namespace Modules\Core\Contracts;

/**
 * ARCHI-L1 § contrats_reportes.RG_23_et_EF_1_7, ADR-L1-07 — RG-23, volet
 * « titulaire de comptes ».
 *
 * suivi.affectation_compte n'existe pas en L1 (lot L3). Repli par defaut :
 * Modules\Core\Services\Repli\ComptesDetenusIndisponibles. C'est
 * Modules\Suivi (L3) qui remplacera la liaison par defaut dans
 * SuiviServiceProvider — le core ne connait pas suivi (RGL0-04).
 */
interface FournisseurComptesDetenus
{
    /**
     * RG-23 — nombre de comptes (tiers) dont l'utilisateur est TITULAIRE.
     * NULL = la capacite n'existe pas encore. ZERO = compte reel, aucun
     * compte detenu.
     */
    public function comptesDetenusPar(int $utilisateurId): ?int;
}
