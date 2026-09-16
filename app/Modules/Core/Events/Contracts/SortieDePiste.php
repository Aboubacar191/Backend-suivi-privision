<?php

namespace Modules\Core\Events\Contracts;

/**
 * ARCHI-L2 § ADR-L2-01 point (3.e) — interface COMMUNE a
 * Modules\Core\Events\PistePerdue et Modules\Core\Events\PisteAbandonnee.
 * L'ecouteur pilotage SortirDuPipeline (RG-P09, L5) s'enregistre SUR
 * L'INTERFACE : le dispatcher Laravel resout les ecouteurs des interfaces
 * implementees, un seul ecouteur couvre donc les deux evenements sans les
 * confondre. Deux classes distinctes (pas une seule avec un drapeau) parce
 * que le metier les distingue (motif de perte contre abandon) et que L7
 * devra les compter separement.
 */
interface SortieDePiste
{
    public function pisteId(): int;

    public function filialeId(): int;

    public function motifId(): ?int;

    public function sortieLe(): string;

    public function declencheurUtilisateurId(): ?int;
}
