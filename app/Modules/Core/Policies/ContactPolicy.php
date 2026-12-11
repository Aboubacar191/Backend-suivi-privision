<?php

namespace Modules\Core\Policies;

use Modules\Core\Contracts\FournisseurComptesDetenus;
use Modules\Core\Models\Contact;
use Modules\Core\Models\Utilisateur;
use Modules\Core\Policies\Concerns\RolesCumules;

/**
 * ARCHI-L2 § ADR-L2-02 — squelette impose, voir Modules\Core\Policies\TiersPolicy
 * pour le docbloc complet des invariants (GARDE 1, GARDE 2, monotonie).
 *
 * Un contact n'a pas de titulaire propre : son acces se DERIVE de celui du
 * tiers auquel il appartient.
 *
 * AUCUNE methode delete/supprimer : la sortie est actif=false
 * (ContactPolicy::desactiver), jamais une suppression physique.
 *
 * Audit du 2026-12-08 (simulation SC-01, audit admin_groupe) — MEME CORRECTIF
 * QUE TiersPolicy (lire son docbloc) : Contact::appartientAuTitulaire()/
 * releveDeLequipe() derivaient de Tiers.titulaire_id, JAMAIS synchronise par
 * une affectation reelle. FournisseurComptesDetenus remplace ces deux
 * predicats de modele, desormais inutilises (conserves le temps de confirmer
 * qu'aucun autre appelant n'en depend).
 */
class ContactPolicy
{
    public function __construct(
        private readonly FournisseurComptesDetenus $comptesDetenus,
    ) {}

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
            'commercial' => $this->comptesDetenus->estTitulaireActuel($utilisateur->getKey(), $contact->tiers_id) === true,
            'responsable_commercial' => $utilisateur->equipe_id !== null && $this->comptesDetenus->estDetenuParEquipe($utilisateur->equipe_id, $contact->tiers_id) === true,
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
            'commercial' => $this->comptesDetenus->estTitulaireActuel($utilisateur->getKey(), $contact->tiers_id) === true,
            'responsable_commercial' => $utilisateur->equipe_id !== null && $this->comptesDetenus->estDetenuParEquipe($utilisateur->equipe_id, $contact->tiers_id) === true,
            'dg_filiale' => $utilisateur->filiale_id !== null && $utilisateur->filiale_id === $contact->filiale_id,
            'admin_groupe' => false,
            default => false,
        });
    }

    public function desactiver(Utilisateur $utilisateur, Contact $contact): bool
    {
        return RolesCumules::unAuMoins($utilisateur, fn (string $role): bool => match ($role) {
            'commercial' => $this->comptesDetenus->estTitulaireActuel($utilisateur->getKey(), $contact->tiers_id) === true,
            'responsable_commercial' => $utilisateur->equipe_id !== null && $this->comptesDetenus->estDetenuParEquipe($utilisateur->equipe_id, $contact->tiers_id) === true,
            'dg_filiale' => $utilisateur->filiale_id !== null && $utilisateur->filiale_id === $contact->filiale_id,
            'admin_groupe' => false,
            default => false,
        });
    }
}
