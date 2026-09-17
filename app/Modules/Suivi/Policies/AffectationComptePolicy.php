<?php

namespace Modules\Suivi\Policies;

use Modules\Core\Models\Utilisateur;
use Modules\Core\Policies\Concerns\RolesCumules;
use Modules\Suivi\Models\AffectationCompte;

/**
 * ARCHI-L3 § ADR-L3-06 — squelette IMPOSE, recopie SANS AMENAGEMENT du
 * patron d'ARCHI-L1-ADDENDUM / ADR-L2-02 (Modules\Core\Policies\TiersPolicy).
 * Chaque methode publique est UNE SEULE INSTRUCTION : c'est ce qui ne laisse
 * aucun endroit ou ecrire le return anticipe de BUG-L1-14.
 *
 * AUCUNE methode delete/supprimer (RG-22) : la sortie est cloturer()/
 * reaffecter(), jamais une suppression physique.
 */
class AffectationComptePolicy
{
    public function viewAny(Utilisateur $utilisateur): bool
    {
        return RolesCumules::unAuMoins($utilisateur, fn (string $role): bool => match ($role) {
            'commercial', 'responsable_commercial', 'dg_filiale', 'dirigeant_groupe', 'admin_groupe' => true,
            default => false,
        });
    }

    public function view(Utilisateur $utilisateur, AffectationCompte $affectation): bool
    {
        return RolesCumules::unAuMoins($utilisateur, fn (string $role): bool => match ($role) {
            'commercial' => $affectation->commercial_id === $utilisateur->id,
            'responsable_commercial' => $affectation->releveDeLequipe($utilisateur->equipe_id),
            'dg_filiale' => $utilisateur->filiale_id !== null && $utilisateur->filiale_id === $affectation->filiale_id,
            'dirigeant_groupe' => $utilisateur->superviseFiliale($affectation->filiale_id),
            'admin_groupe' => false,
            default => false,
        });
    }

    /**
     * ADR-L3-05 — creation en lot : pouvoir de l'ENCADREMENT (le commercial
     * ne s'auto-affecte pas un portefeuille, meme principe que
     * PistePolicy::changerPorteur).
     */
    public function create(Utilisateur $utilisateur): bool
    {
        return RolesCumules::unAuMoins($utilisateur, fn (string $role): bool => match ($role) {
            'responsable_commercial', 'dg_filiale' => true,
            default => false,
        });
    }

    /**
     * Cloture / edition (objectif, consignes) : le titulaire courant peut
     * agir sur SON affectation, au meme titre que l'encadrement.
     */
    public function update(Utilisateur $utilisateur, AffectationCompte $affectation): bool
    {
        return RolesCumules::unAuMoins($utilisateur, fn (string $role): bool => match ($role) {
            'commercial' => $affectation->commercial_id === $utilisateur->id,
            'responsable_commercial' => $affectation->releveDeLequipe($utilisateur->equipe_id),
            'dg_filiale' => $utilisateur->filiale_id !== null && $utilisateur->filiale_id === $affectation->filiale_id,
            'admin_groupe' => false,
            default => false,
        });
    }

    /**
     * ADR-L3-05 point 3 — reaffecter : pouvoir de l'ENCADREMENT SEUL (PAS de
     * branche 'commercial', comme PistePolicy::changerPorteur).
     */
    public function reaffecter(Utilisateur $utilisateur, AffectationCompte $affectation): bool
    {
        return RolesCumules::unAuMoins($utilisateur, fn (string $role): bool => match ($role) {
            'responsable_commercial' => $affectation->releveDeLequipe($utilisateur->equipe_id),
            'dg_filiale' => $utilisateur->filiale_id !== null && $utilisateur->filiale_id === $affectation->filiale_id,
            'admin_groupe' => false,
            default => false,
        });
    }
}
