<?php

namespace Modules\Core\Policies\Concerns;

use Modules\Core\Models\Utilisateur;
use Modules\Core\Services\JournalAudit;

/**
 * ARCHI-L1 § filtres_cumules.filtre_2_perimetre.journalisation_du_refus.
 *
 * Point d'entree (b) de la journalisation d'un refus de perimetre : toute
 * Policy qui refuse pour cause de perimetre passe par ICI plutot que
 * d'appeler JournalAudit a la main — un seul endroit a ne pas oublier, et un
 * test qui l'oblige (CA-14).
 *
 * CLASSE finale a methode statique, pas un trait PHP, pour la meme raison
 * que Modules\Core\Policies\Concerns\RolesCumules : l'appel statique direct
 * sur un nom de trait est deprecie depuis PHP 8.3.
 */
final class VerifiePerimetre
{
    private function __construct() {}

    /**
     * Rend true si $filialeId figure dans filialesAutorisees() de
     * l'utilisateur. Rend false ET journalise (action=refus_perimetre) dans
     * le cas contraire — jamais l'inverse : un appelant qui oublierait de
     * journaliser un refus serait un defaut de revue, cette methode retire
     * la possibilite de l'oublier.
     */
    public static function dansLePerimetre(
        Utilisateur $utilisateur,
        ?int $filialeId,
        string $objetType,
        ?int $objetId = null,
    ): bool {
        if ($filialeId !== null && in_array($filialeId, $utilisateur->filialesAutorisees(), true)) {
            return true;
        }

        app(JournalAudit::class)->refusPerimetre(
            $utilisateur->getKey(),
            $filialeId,
            $objetType,
            $objetId,
            request()->ip() ?? '',
        );

        return false;
    }

    /**
     * ARCHI-L1-ADDENDUM, ADR-L1-11 point (7) — destinee a la branche
     * 'dirigeant_groupe' d'une Policy commerciale. Consulte UNIQUEMENT
     * perimetreDeSupervision() (via Utilisateur::superviseFiliale()),
     * jamais l'ensemble UNI entre roles (Utilisateur::filialesAutorisees,
     * ensemble de STRUCTURE) : invariant de non-contamination.
     */
    public static function superviseCetteFiliale(
        Utilisateur $utilisateur,
        ?int $filialeId,
        string $objetType,
        ?int $objetId = null,
    ): bool {
        if ($filialeId !== null && $utilisateur->superviseFiliale($filialeId)) {
            return true;
        }

        app(JournalAudit::class)->refusPerimetre(
            $utilisateur->getKey(),
            $filialeId,
            $objetType,
            $objetId,
            request()->ip() ?? '',
        );

        return false;
    }

    /**
     * ARCHI-L1-ADDENDUM, ADR-L1-11 point (7) — destinee aux branches
     * mono-filiale (commercial, responsable_commercial, dg_filiale) d'une
     * Policy commerciale. Compare a $utilisateur->filiale_id, jamais a un
     * ensemble uni.
     */
    public static function estSaFiliale(
        Utilisateur $utilisateur,
        ?int $filialeId,
        string $objetType,
        ?int $objetId = null,
    ): bool {
        if ($filialeId !== null && $utilisateur->filiale_id !== null && $utilisateur->filiale_id === $filialeId) {
            return true;
        }

        app(JournalAudit::class)->refusPerimetre(
            $utilisateur->getKey(),
            $filialeId,
            $objetType,
            $objetId,
            request()->ip() ?? '',
        );

        return false;
    }
}
