<?php

namespace Modules\Suivi\Contracts;

use Modules\Core\Models\Utilisateur;

/**
 * ARCHI-L3 § ADR-L3-06 — SpectrePolicy gouverne DEUX modeles distincts
 * (suivi.spectre_decision, porte par un TIERS, et suivi.spectre_piste, porte
 * par une PISTE) avec UNE SEULE classe de Policy. Cette interface est le
 * point commun qui permet au squelette de Policy impose (une seule
 * instruction, GARDE 1) de rester ecrit UNE FOIS pour les deux modeles : les
 * predicats eux-memes vivent dans CHAQUE MODELE (Concerns\
 * AccessibleParTiersCommercial / Concerns\AccessibleParPisteCommercial), pas
 * dans la Policy — « elle protege le COMPOSEUR de roles, pas le predicat
 * metier » (docblock de FormeDesPoliciesCommercialesTest).
 */
interface SpectreAccessible
{
    /**
     * RG-27/RG-29 pour spectre_decision (detention du compte OU piste active
     * chez ce tiers) ; porteur/co-commercial de la piste pour spectre_piste.
     */
    public function accessibleParCommercial(Utilisateur $utilisateur): bool;

    public function releveDeLequipe(?int $equipeId): bool;

    /**
     * Les deux modeles portent filiale_id (regle 2 de CLAUDE.md), mais
     * l'interface ne peut pas typer une PROPRIETE : cette methode l'expose
     * a SpectrePolicy sans que celle-ci ait a connaitre le type concret.
     */
    public function filialeId(): int;
}
