<?php

namespace Modules\Core\Policies;

use Modules\Core\Models\Activite;
use Modules\Core\Models\Utilisateur;
use Modules\Core\Policies\Concerns\RolesCumules;

/**
 * ARCHI-L2 § ADR-L2-02 — squelette impose, voir Modules\Core\Policies\TiersPolicy
 * pour le docbloc complet des invariants (GARDE 1, GARDE 2, monotonie).
 *
 * RG-10 — AUCUNE methode delete/supprimer, AUCUNE methode « modifier » sans
 * borne : au-dela du delai parametre, seul corriger() (Core\Services\
 * EnregistrementActivite::corriger()) reste ouvert, update() lui-meme reste
 * autorise par la Policy mais refuse par le SERVICE (RefusMetier 403,
 * 'activite_hors_delai_modification') — la Policy dit QUI peut agir sur QUEL
 * objet, le service dit QUAND l'action reste possible (deux responsabilites
 * distinctes, RG-10 n'a aucune contrainte de base qui la porte).
 */
class ActivitePolicy
{
    public function viewAny(Utilisateur $utilisateur): bool
    {
        return RolesCumules::unAuMoins($utilisateur, fn (string $role): bool => match ($role) {
            'commercial', 'responsable_commercial', 'dg_filiale', 'dirigeant_groupe', 'admin_groupe' => true,
            default => false,
        });
    }

    public function view(Utilisateur $utilisateur, Activite $activite): bool
    {
        return RolesCumules::unAuMoins($utilisateur, fn (string $role): bool => match ($role) {
            'commercial' => $activite->appartientA($utilisateur),
            'responsable_commercial' => $activite->releveDeLequipe($utilisateur->equipe_id),
            'dg_filiale' => $utilisateur->filiale_id !== null && $utilisateur->filiale_id === $activite->filiale_id,
            'dirigeant_groupe' => $utilisateur->superviseFiliale($activite->filiale_id),
            'admin_groupe' => false,
            default => false,
        });
    }

    public function create(Utilisateur $utilisateur): bool
    {
        return RolesCumules::unAuMoins($utilisateur, fn (string $role): bool => match ($role) {
            'commercial', 'responsable_commercial', 'dg_filiale' => true,
            default => false,
        });
    }

    public function update(Utilisateur $utilisateur, Activite $activite): bool
    {
        return RolesCumules::unAuMoins($utilisateur, fn (string $role): bool => match ($role) {
            'commercial' => $activite->appartientA($utilisateur),
            'responsable_commercial' => $activite->releveDeLequipe($utilisateur->equipe_id),
            'dg_filiale' => $utilisateur->filiale_id !== null && $utilisateur->filiale_id === $activite->filiale_id,
            'admin_groupe' => false,
            default => false,
        });
    }

    /**
     * RG-10, RG-22 — au-dela du delai de modification, un correctif trace
     * (Core\Services\EnregistrementActivite::corriger()).
     */
    public function corriger(Utilisateur $utilisateur, Activite $activite): bool
    {
        return RolesCumules::unAuMoins($utilisateur, fn (string $role): bool => match ($role) {
            'commercial' => $activite->appartientA($utilisateur),
            'responsable_commercial' => $activite->releveDeLequipe($utilisateur->equipe_id),
            'dg_filiale' => $utilisateur->filiale_id !== null && $utilisateur->filiale_id === $activite->filiale_id,
            'admin_groupe' => false,
            default => false,
        });
    }
}
