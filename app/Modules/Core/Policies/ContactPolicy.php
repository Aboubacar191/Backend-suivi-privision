<?php

namespace Modules\Core\Policies;

use Modules\Core\Models\Contact;
use Modules\Core\Models\Utilisateur;
use Modules\Core\Policies\Concerns\RolesCumules;

/**
 * ARCHI-L2 § ADR-L2-02 — squelette impose, voir Modules\Core\Policies\TiersPolicy
 * pour le docbloc complet des invariants (GARDE 1, GARDE 2, monotonie).
 *
 * Un contact n'a pas de titulaire propre : son acces se DERIVE de celui du
 * tiers auquel il appartient (Contact::appartientAuTitulaire/releveDeLequipe).
 *
 * AUCUNE methode delete/supprimer : la sortie est actif=false
 * (ContactPolicy::desactiver), jamais une suppression physique.
 */
class ContactPolicy
{
    public function viewAny(Utilisateur $utilisateur): bool
    {
        return RolesCumules::unAuMoins($utilisateur, fn (string $role): bool => match ($role) {
            'commercial', 'responsable_commercial', 'dg_filiale', 'dirigeant_groupe', 'admin_groupe' => true,
            default => false,
        });
    }

    public function view(Utilisateur $utilisateur, Contact $contact): bool
    {
        return RolesCumules::unAuMoins($utilisateur, fn (string $role): bool => match ($role) {
            'commercial' => $contact->appartientAuTitulaire($utilisateur),
            'responsable_commercial' => $contact->releveDeLequipe($utilisateur->equipe_id),
            'dg_filiale' => $utilisateur->filiale_id !== null && $utilisateur->filiale_id === $contact->filiale_id,
            'dirigeant_groupe' => $utilisateur->superviseFiliale($contact->filiale_id),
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

    public function update(Utilisateur $utilisateur, Contact $contact): bool
    {
        return RolesCumules::unAuMoins($utilisateur, fn (string $role): bool => match ($role) {
            'commercial' => $contact->appartientAuTitulaire($utilisateur),
            'responsable_commercial' => $contact->releveDeLequipe($utilisateur->equipe_id),
            'dg_filiale' => $utilisateur->filiale_id !== null && $utilisateur->filiale_id === $contact->filiale_id,
            'admin_groupe' => false,
            default => false,
        });
    }

    public function desactiver(Utilisateur $utilisateur, Contact $contact): bool
    {
        return RolesCumules::unAuMoins($utilisateur, fn (string $role): bool => match ($role) {
            'commercial' => $contact->appartientAuTitulaire($utilisateur),
            'responsable_commercial' => $contact->releveDeLequipe($utilisateur->equipe_id),
            'dg_filiale' => $utilisateur->filiale_id !== null && $utilisateur->filiale_id === $contact->filiale_id,
            'admin_groupe' => false,
            default => false,
        });
    }
}
