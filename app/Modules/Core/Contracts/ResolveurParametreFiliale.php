<?php

namespace Modules\Core\Contracts;

/**
 * RG-10 (delai_modification_activite_heures) et EF-4.3/RG-25
 * (validation_conversion_active) lisent core.parametre_filiale
 * (docs/schema-donnees.md lignes 123-165). Cette table fait partie des huit
 * objets « [A MIGRER — validation MOA requise] » VALIDES par la MOA le
 * 14/09/2026 (docs/decisions.md) mais PAS ENCORE CREEE EN BASE, et ARCHI-L2
 * ne la porte pas dans ses dix entites de modele_donnees : aucune migration
 * ne la cree en L2. Cette mission (evenements/services/policies/tests) est
 * EXPLICITEMENT sans droit d'ecrire une migration (« elles sont appliquees,
 * elles ne se modifient plus »).
 *
 * Meme geste qu'ADR-L1-07 (Modules\Core\Contracts\FournisseurPortefeuillePistes) :
 * poser le CONTRAT sans en simuler l'existence, lier un repli PAR DEFAUT
 * documente (Modules\Core\Services\Repli\ParametresFilialeParDefaut, valeurs
 * de schema-donnees.md lignes 152 et 156), et laisser le lot qui migrera
 * core.parametre_filiale fournir l'implementation reelle sans changer un
 * seul appelant. Signale au chef de projet (ambiguite MOA du rapport de
 * livraison) : ce repli ne permet AUCUN reglage par filiale tant que la
 * table n'existe pas.
 */
interface ResolveurParametreFiliale
{
    /**
     * RG-10, EF-8.4, EF-2.6 — delai, en heures, pendant lequel une activite
     * reste librement modifiable apres sa creation. Au-dela, seul un
     * correctif trace est possible (Core\Services\EnregistrementActivite).
     */
    public function delaiModificationActiviteHeures(int $filialeId): int;

    /**
     * EF-4.3, RG-25 — si vrai, une conversion prospect -> client demandee
     * reste EN ATTENTE jusqu'a validation explicite d'un responsable
     * (Core\Services\ConversionTiers::valider()). Si faux, la conversion est
     * immediate des la demande.
     */
    public function validationConversionActive(int $filialeId): bool;

    /**
     * ARB-L3-03, RG-28, EF-5.8 — delai, en jours, au-dela duquel une
     * affectation de compte ACTIVE sans aucune core.activite enregistree sur
     * son tiers est comptee 'compte_non_travaille' par
     * Modules\Suivi\Services\ChargePortefeuille. LU DANS LE PARAMETRE DE LA
     * FILIALE, jamais code en dur (docs/schema-donnees.md ligne 157).
     */
    public function delaiCompteNonTravailleJours(int $filialeId): int;

    /**
     * RG-P13, EF-P5.9 — docs/schema-donnees.md ligne 162, docs/calculs.md
     * § 2 (ARCHI-L5 § conventions.structure_des_services_de_L5, entree
     * Pilotage\Services\ValeurPiste). Nombre de mois de recurrent mensuel HT
     * comptabilises dans la valeur d'une piste tant qu'aucune duree
     * d'engagement plus precise n'est retenue. LU DANS LE PARAMETRE DE LA
     * FILIALE, jamais code en dur dans Pilotage.
     */
    public function dureeComptabilisationMois(int $filialeId): int;
}
