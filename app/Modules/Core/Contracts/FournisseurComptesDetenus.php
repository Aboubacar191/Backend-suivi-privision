<?php

namespace Modules\Core\Contracts;

/**
 * ARCHI-L1 § contrats_reportes.RG_23_et_EF_1_7, ADR-L1-07 — RG-23, volet
 * « titulaire de comptes ».
 *
 * suivi_affectation_compte n'existe pas en L1 (lot L3). Repli par defaut :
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

    /**
     * Audit du 2026-12-08 (simulation SC-01, audit admin_groupe) — RG-27 :
     * est-ce que CET utilisateur est le titulaire ACTUEL de CE tiers
     * precis ? NULL = la capacite n'existe pas encore (L1, meme convention
     * que comptesDetenusPar()). Ajoutee pour Modules\Core\Policies\
     * TiersPolicy::update()/archiver()/convertir(), qui autorisaient jusqu'ici
     * un commercial via Tiers.titulaire_id — un champ JAMAIS synchronise
     * par une affectation reelle (seul l'import CRM legacy l'ecrit, voir
     * crm-b2b-frontend core/http/compte.service.ts, audit du 2026-12-03) :
     * tout commercial reellement titulaire via le circuit normal
     * (suivi_affectation_compte) se voyait refuser ces trois actions sur
     * son propre compte.
     */
    public function estTitulaireActuel(int $utilisateurId, int $tiersId): ?bool;

    /**
     * Audit du 2026-12-08 (simulation SC-01, audit admin_groupe) — MEME
     * MOTIF QUE estTitulaireActuel() ci-dessus, pour la branche
     * 'responsable_commercial' des memes quatre methodes de TiersPolicy.
     * Celles-ci appelaient Modules\Core\Models\Tiers::releveDeLequipe(),
     * qui compare $equipeId a $this->titulaire?->equipe_id — LA MEME
     * relation titulaire_id, morte pour la meme raison. NULL = la capacite
     * n'existe pas encore.
     */
    public function estDetenuParEquipe(int $equipeId, int $tiersId): ?bool;
}
