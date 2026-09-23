<?php

namespace Modules\Suivi\Policies;

use Modules\Core\Models\Utilisateur;
use Modules\Core\Policies\Concerns\RolesCumules;
use Modules\Suivi\Models\ModeleDevis;
use Modules\Suivi\Models\TexteType;

/**
 * ARCHI-L4 § ADR-L4-08 — UNE Policy pour DEUX modeles qui partagent nature,
 * roles et cycle de vie : suivi.modele_devis (entete/pied/mentions
 * legales/logo du PDF) et suivi.texte_type (textes reutilisables). Nature
 * STRUCTURE (ni prix, ni client, ni montant, contrairement au catalogue) :
 * l'admin groupe ADMINISTRE ce parametrage d'edition, a la difference des
 * trois Policies commerciales de L4 (AMB-L4-05, decision d'architecte
 * signalee).
 *
 * Enregistree DEUX FOIS dans SuiviServiceProvider (ModeleDevis::class ET
 * TexteType::class -> ModeleEditionPolicy::class).
 *
 * HORS PERIMETRE D'API-L4 (aucune route ne les expose : « migres par L4
 * mais exposes par AUCUN chemin de docs/api.md ») — cette Policy existe
 * neanmoins des maintenant : « un endpoint sans Policy est un manquement
 * BLOQUANT » (docs/dette-bugs.md ligne 46) s'applique par anticipation, des
 * que le modele existe (docs/securite-droits.md ligne 35, « une Policy par
 * modele »).
 */
class ModeleEditionPolicy
{
    public function viewAny(Utilisateur $utilisateur): bool
    {
        return RolesCumules::unAuMoins($utilisateur, fn (string $role): bool => match ($role) {
            'commercial', 'responsable_commercial', 'dg_filiale', 'dirigeant_groupe', 'admin_groupe' => true,
            default => false,
        });
    }

    public function create(Utilisateur $utilisateur): bool
    {
        return RolesCumules::unAuMoins($utilisateur, fn (string $role): bool => match ($role) {
            'commercial' => false,
            'responsable_commercial' => true,
            'dg_filiale' => true,
            'admin_groupe' => true,
            default => false,
        });
    }

    public function update(Utilisateur $utilisateur, ModeleDevis|TexteType $objet): bool
    {
        return RolesCumules::unAuMoins($utilisateur, fn (string $role): bool => match ($role) {
            'commercial' => false,
            'responsable_commercial' => $utilisateur->filiale_id !== null && $utilisateur->filiale_id === $objet->filiale_id,
            'dg_filiale' => $utilisateur->filiale_id !== null && $utilisateur->filiale_id === $objet->filiale_id,
            'admin_groupe' => true,
            default => false,
        });
    }
}
