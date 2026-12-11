<?php

namespace Modules\Suivi\Policies;

use Modules\Core\Models\Piste;
use Modules\Core\Models\Utilisateur;
use Modules\Core\Policies\Concerns\RolesCumules;
use Modules\Suivi\Models\DocumentPiste;

/**
 * Decision LLM Council D1 (16/11/2026) — suivi_document_piste.
 * Meme regime d'autorisation sur la piste parente que PistePolicy::view /
 * update, avec un seul return et zero flot de controle.
 */
class DocumentPistePolicy
{
    public function viewAny(Utilisateur $utilisateur, Piste $piste): bool
    {
        return RolesCumules::unAuMoins($utilisateur, fn (string $role): bool => match ($role) {
            'commercial' => $piste->porteur_id === $utilisateur->id || $piste->estCoCommercial($utilisateur),
            'responsable_commercial' => $piste->releveDeLequipe($utilisateur->equipe_id),
            'dg_filiale' => $utilisateur->filiale_id !== null && $utilisateur->filiale_id === $piste->filiale_id,
            'dirigeant_groupe' => $utilisateur->superviseFiliale($piste->filiale_id),
            'admin_groupe' => false,
            default => false,
        });
    }

    public function view(Utilisateur $utilisateur, DocumentPiste $document): bool
    {
        return RolesCumules::unAuMoins($utilisateur, fn (string $role): bool => match ($role) {
            'commercial' => $document->piste->porteur_id === $utilisateur->id || $document->piste->estCoCommercial($utilisateur),
            'responsable_commercial' => $document->piste->releveDeLequipe($utilisateur->equipe_id),
            'dg_filiale' => $utilisateur->filiale_id !== null && $utilisateur->filiale_id === $document->filiale_id,
            'dirigeant_groupe' => $utilisateur->superviseFiliale($document->filiale_id),
            'admin_groupe' => false,
            default => false,
        });
    }

    public function create(Utilisateur $utilisateur, Piste $piste): bool
    {
        return RolesCumules::unAuMoins($utilisateur, fn (string $role): bool => match ($role) {
            'commercial' => $piste->porteur_id === $utilisateur->id || $piste->estCoCommercial($utilisateur),
            'responsable_commercial' => $piste->releveDeLequipe($utilisateur->equipe_id),
            'dg_filiale' => $utilisateur->filiale_id !== null && $utilisateur->filiale_id === $piste->filiale_id,
            'dirigeant_groupe' => false,
            'admin_groupe' => false,
            default => false,
        });
    }

    public function archiver(Utilisateur $utilisateur, DocumentPiste $document): bool
    {
        return RolesCumules::unAuMoins($utilisateur, fn (string $role): bool => match ($role) {
            'commercial' => $document->piste->porteur_id === $utilisateur->id || $document->piste->estCoCommercial($utilisateur),
            'responsable_commercial' => $document->piste->releveDeLequipe($utilisateur->equipe_id),
            'dg_filiale' => $utilisateur->filiale_id !== null && $utilisateur->filiale_id === $document->filiale_id,
            'dirigeant_groupe' => false,
            'admin_groupe' => false,
            default => false,
        });
    }
}
