<?php

namespace Modules\Core\Services;

use Illuminate\Pagination\LengthAwarePaginator;
use Modules\Core\Models\Utilisateur;

/**
 * API-L1 GET /utilisateurs, parametres q/actif/equipe_id/role — CDC § 6.
 *
 * NOUVEAU en mission S4c (couche HTTP). Modules\Core\Services\ServiceUtilisateur::liste()
 * (livre, non modifie) ne prend qu'un $parPage et ne permet donc pas les
 * filtres exiges par API-L1. Plutot que de modifier un fichier livre, ce
 * service s'appuie sur le meme point d'entree documente et public,
 * Modules\Core\Models\Utilisateur::visiblesPar() (ADR-L1-04, « SEUL point
 * d'entree autorise »), et y ajoute les filtres du contrat. A signaler au
 * tech-lead pour une eventuelle fusion avec ServiceUtilisateur en L2.
 */
class ServiceRechercheUtilisateur
{
    /**
     * « equipe_id... Jamais elargissant : une equipe hors perimetre rend
     * une liste vide » (API-L1) — atteint naturellement ici : visiblesPar()
     * restreint deja la requete de base, un equipe_id hors de ce sous-
     * ensemble ne peut donc jamais ajouter de ligne.
     *
     * @return LengthAwarePaginator<int, Utilisateur>
     */
    public function liste(
        Utilisateur $courant,
        ?string $q,
        ?bool $actif,
        ?int $equipeId,
        ?string $role,
        int $parPage = 25,
    ): LengthAwarePaginator {
        $requete = Utilisateur::visiblesPar($courant);

        if ($q !== null && $q !== '') {
            $aiguille = '%'.mb_strtolower($q).'%';
            $requete->where(function ($sous) use ($aiguille): void {
                $sous->whereRaw('lower(nom) like ?', [$aiguille])
                    ->orWhereRaw('lower(prenom) like ?', [$aiguille])
                    ->orWhereRaw('lower(email) like ?', [$aiguille]);
            });
        }

        if ($actif !== null) {
            $requete->where('actif', $actif);
        }

        if ($equipeId !== null) {
            $requete->where('equipe_id', $equipeId);
        }

        if ($role !== null) {
            $requete->whereHas('roles', fn ($sous) => $sous->where('name', $role));
        }

        return $requete->orderBy('nom')->orderBy('prenom')->paginate($parPage);
    }
}
