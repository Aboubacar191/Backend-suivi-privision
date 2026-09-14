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
 */
interface ExposeFilialesAutorisees
{
    /**
     * Identifiants des filiales visibles par l'utilisateur, selon la
     * matrice de docs/securite-droits.md § 2. Jamais vide pour un utilisateur
     * actif : un utilisateur sans filiale visible ne doit pas exister.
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
}
