<?php

namespace Modules\Core\Contracts;

/**
 * RGL0-05, CA-04 — contrat exige de tout modele utilisateur authentifiable
 * dont depend le cloisonnement par filiale (voir le trait
 * Modules\Core\Models\Concerns\AppartientAFiliale et son Global Scope
 * Modules\Core\Models\Scopes\FiltragePerimetreFiliale).
 *
 * docs/securite-droits.md § 2 donne la matrice filialesAutorisees() par
 * role : commercial / responsable_commercial / dg_filiale -> sa filiale ;
 * dirigeant_groupe -> celles de perimetre_supervision ; admin_groupe ->
 * toutes, mais aucune donnee commerciale (verifie par les Policies, pas ici).
 *
 * core.utilisateur n'existe pas encore (lot L1, docs/lots.md) : ce lot L0
 * pose le contrat sans en simuler l'implementation — App\Models\User ne
 * l'implemente pas dans ce lot, honnetement, plutot que de faire semblant
 * d'avoir des roles qui n'existent pas.
 *
 * ARCHI-L1-ADDENDUM, ADR-L1-11 point (2) — INVARIANT DE NON-CONTAMINATION :
 * il existe deux ensembles de filiales, de nature differente et non
 * interchangeables. filialesAutorisees() (INCHANGE) sert le perimetre de
 * STRUCTURE ET DE CONTEXTE ; perimetreCommercial() sert le CONTENU
 * COMMERCIAL. Une branche de role d'une Policy commerciale ne lit JAMAIS
 * filialesAutorisees() : elle n'a le droit de consulter que des ensembles
 * derives de son propre role (superviseFiliale() pour dirigeant_groupe).
 */
interface ExposeFilialesAutorisees
{
    /**
     * Identifiants des filiales visibles par l'utilisateur, selon la
     * matrice de docs/securite-droits.md § 2. Jamais vide pour un utilisateur
     * actif : un utilisateur sans filiale visible ne doit pas exister.
     *
     * Perimetre de STRUCTURE ET DE CONTEXTE (ADR-L1-11) : sert le middleware
     * contexte.filiale, le Global Scope des modeles de nature Structure et
     * les Policies de structure. N'accorde AUCUN droit sur le contenu
     * commercial — voir perimetreCommercial().
     *
     * @return list<int>
     */
    public function filialesAutorisees(): array;

    /**
     * Filiale de rattachement de l'utilisateur, utilisee pour renseigner
     * filiale_id a la creation d'un modele quand l'appelant ne le fournit
     * pas explicitement. Null pour un compte groupe (dirigeant_groupe,
     * admin_groupe) — docs/schema-donnees.md § core.utilisateur.
     */
    public function filialeId(): ?int;

    /**
     * ARCHI-L1-ADDENDUM, ADR-L1-11 point (2) — perimetre de CONTENU
     * COMMERCIAL. Union des CONTRIBUTIONS des seuls roles porteurs d'un
     * droit commercial. Sert le Global Scope des modeles de nature
     * Commerciale (L2 et au-dela). Peut etre VIDE (admin_groupe n'y verse
     * rien : absence d'octroi, pas interdiction) sans que cela retire quoi
     * que ce soit a un autre role du meme compte (element neutre de
     * l'union).
     *
     * @return list<int>
     */
    public function perimetreCommercial(): array;

    /**
     * ARCHI-L1-ADDENDUM, ADR-L1-11 point (2) — SEULE porte d'entree
     * autorisee de la branche 'dirigeant_groupe' d'une Policy commerciale.
     * Ne lit QUE core.perimetre_supervision (perimetreDeSupervision()),
     * jamais un ensemble uni entre plusieurs roles.
     */
    public function superviseFiliale(int $filialeId): bool;
}
