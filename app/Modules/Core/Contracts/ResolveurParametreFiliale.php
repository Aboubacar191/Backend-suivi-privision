<?php

namespace Modules\Core\Contracts;

/**
 * RG-10 (delai_modification_activite_heures) et EF-4.3/RG-25
 * (validation_conversion_active) lisent core.parametre_filiale
 * (docs/schema-donnees.md lignes 123-178). Cette table fait partie des huit
 * objets « [A MIGRER — validation MOA requise] » VALIDES par la MOA le
 * 14/09/2026 (docs/decisions.md).
 *
 * ADR-L6-08, BUG-L6-01 (clot BUG-L5-03) : core.parametre_filiale est MIGREE
 * depuis L4 et son implementation REELLE, Modules\Core\Services\
 * ParametresFilialeEnBase, est desormais liee dans CoreServiceProvider —
 * elle LIT la table et retombe sur Modules\Core\Services\Repli\
 * ParametresFilialeParDefaut (le DEFAUT COMPOSE, qui n'est pas supprime) pour
 * les cles absentes. Meme geste qu'ADR-L1-07
 * (Modules\Core\Contracts\FournisseurPortefeuillePistes) : le contrat n'a pas
 * change de forme pour les quatre methodes historiques, aucun appelant n'a
 * ete modifie.
 *
 * TROIS METHODES AJOUTEES PAR ADR-L6-08 : seuilEcartHypothesePct(),
 * seuilEcartAlertePct() (EF-P6.8, EF-P7.7) et delaiScorePerimeJours()
 * (RG-P07, EF-P4.6 — CLOT BUG-L5-03). Les deux seuils rendent une CHAINE
 * decimale, jamais un flottant (standards.taux_parts_et_poids).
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

    /**
     * ADR-L6-08, EF-P6.8 — seuil parametrable au-dela duquel un ecart entre
     * une hypothese saisie et sa valeur observee est signale. CHAINE
     * DECIMALE ('10' signifie DIX POUR CENT), jamais un flottant. La
     * conversion en dix-milliemes (pct_e4 = valeur x 100) vit dans
     * Pilotage\Services\CalculCascade, pas ici.
     */
    public function seuilEcartHypothesePct(int $filialeId): string;

    /**
     * ADR-L6-08, EF-P7.7 — seuil parametrable de franchissement d'ecart qui
     * declenche l'alerte de statut de periode. CHAINE DECIMALE, meme
     * discipline que seuilEcartHypothesePct().
     */
    public function seuilEcartAlertePct(int $filialeId): string;

    /**
     * ADR-L6-08, RG-P07, EF-P4.6 — CLOT BUG-L5-03 : delai, en jours,
     * au-dela duquel une evaluation est consideree perimee en l'absence de
     * reevaluation. LU DANS LE PARAMETRE DE LA FILIALE, jamais code en dur.
     */
    public function delaiScorePerimeJours(int $filialeId): int;

    /**
     * ARCHI-L7 § _ce_qui_a_ete_MESURE_pour_ce_contrat point 25 — DEUX
     * METHODES AJOUTEES PAR L7d, dont les CLES sont DEJA dans la liste
     * blanche du dictionnaire (docs/schema-donnees.md ligne 153,
     * chk_parametre_filiale_cle) : ce n'est donc PAS un ajout au schema.
     * RG-17, EF-13.4 — delai, en jours, au-dela duquel une piste NON
     * ARCHIVEE de statut 'qualification', 'en_cours', 'offre_emise' ou
     * 'negociation' sans activite recente est comptee « dormante » par
     * GET /suivi/tableaux-de-bord/equipe. LU DANS LE PARAMETRE DE LA
     * FILIALE, jamais code en dur.
     */
    public function delaiPisteDormanteJours(int $filialeId): int;

    /**
     * ARCHI-L7 § _ce_qui_a_ete_MESURE_pour_ce_contrat point 25 — docs/
     * schema-donnees.md ligne 154. EF-2.6, EF-13.2 — delai, en jours, avant
     * l'echeance d'une action de suivi au-dela duquel une notification
     * 'action_echeance_proche' est emise. HORS PERIMETRE DE L7d (les
     * commandes planifiees d'emission ne sont pas de ce lot) : la methode
     * est ajoutee ici parce que le contrat expose SEPT methodes et qu'il en
     * manquait DEUX pour L7, mais elle n'a AUCUN appelant dans cette
     * mission.
     */
    public function delaiRelanceAvantEcheanceJours(int $filialeId): int;
}
