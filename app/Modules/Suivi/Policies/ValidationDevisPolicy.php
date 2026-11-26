<?php

namespace Modules\Suivi\Policies;

use Modules\Core\Models\Utilisateur;
use Modules\Core\Policies\Concerns\RolesCumules;
use Modules\Suivi\Models\ValidationDevis;

/**
 * ARCHI-L4 § ADR-L4-08 — RG-31, separation des taches. viewAny() ET
 * valider() PORTENT LA MEME TABLE DE ROLES, BRANCHE POUR BRANCHE
 * (API-L4, GET /suivi/validations-devis : « SA TABLE DE ROLES EST
 * IDENTIQUE, BRANCHE POUR BRANCHE, A CELLE DE ValidationDevisPolicy::
 * valider »). viewAny() n'a pas d'objet (c'est une CAPACITE DE LISTE, la
 * restriction fine — niveau, auteur exclu — vit dans la requete de la file,
 * Suivi\Services\CircuitValidationDevis::fileAttente) ; valider() l'a et
 * applique EN PLUS l'exclusion du valideur-auteur et le filtre de niveau,
 * exactement comme prescrit par ADR-L4-08.
 *
 * L'EXCLUSION DU VALIDEUR-AUTEUR EST UNE CONJONCTION A L'INTERIEUR DE CHAQUE
 * BRANCHE, jamais un refus place avant le match (BUG-L1-14) : elle retire un
 * octroi a UN role, elle n'en retire aucun aux autres.
 *
 * AUCUNE branche 'dirigeant_groupe' NULLE PART ICI : il lit, il n'arbitre
 * jamais (RG-06). 'commercial' => false : il lit ses propres devis par les
 * chemins de core, pas par une file de valideur. 'admin_groupe' => false
 * (aucun acces au contenu commercial).
 */
class ValidationDevisPolicy
{
    public function viewAny(Utilisateur $utilisateur): bool
    {
        return RolesCumules::unAuMoins($utilisateur, fn (string $role): bool => match ($role) {
            'commercial' => false,
            'responsable_commercial' => true,
            'dg_filiale' => true,
            'admin_groupe' => false,
            default => false,
        });
    }

    public function valider(Utilisateur $utilisateur, ValidationDevis $validation): bool
    {
        return RolesCumules::unAuMoins($utilisateur, fn (string $role): bool => match ($role) {
            'commercial' => false,
            'responsable_commercial' => $validation->niveau === 1
                && $validation->devis->releveDUneDesEquipes($utilisateur->equipeIdsDirigees())
                && $utilisateur->getKey() !== $validation->devis->created_by,
            'dg_filiale' => $utilisateur->filiale_id !== null
                && $utilisateur->filiale_id === $validation->filiale_id
                && $utilisateur->getKey() !== $validation->devis->created_by,
            'admin_groupe' => false,
            default => false,
        });
    }
}
