<?php

namespace Modules\Core\Services;

use Illuminate\Pagination\LengthAwarePaginator;
use Modules\Core\Exceptions\EquipeHorsFiliale;
use Modules\Core\Models\Equipe;
use Modules\Core\Models\Utilisateur;

/**
 * ARCHI-L1 § ADR-L1-04 — SEUL point d'entree autorise pour lister ou
 * modifier des utilisateurs : un controleur qui appellerait
 * Utilisateur::query() directement est un defaut de revue (filet (1) de
 * ADR-L1-04.consequences_acceptees). US-12, US-15.
 */
class ServiceUtilisateur
{
    public function __construct(private readonly JournalAudit $journal) {}

    /**
     * @return LengthAwarePaginator<int, Utilisateur>
     */
    public function liste(Utilisateur $courant, int $parPage = 25): LengthAwarePaginator
    {
        return Utilisateur::visiblesPar($courant)
            ->orderBy('nom')
            ->orderBy('prenom')
            ->paginate($parPage);
    }

    public function trouver(Utilisateur $courant, int $id): ?Utilisateur
    {
        return Utilisateur::visiblesPar($courant)->find($id);
    }

    /**
     * US-12 — creation par admin_groupe (verifie par la Policy en amont).
     *
     * ARCHI-L1 § modele_donnees « core.equipe » : « le service verifie que
     * responsable_id designe un utilisateur DE LA MEME filiale » — regle
     * symetrique appliquee ici a l'affectation d'un membre a une equipe :
     * equipe_id doit appartenir a la MEME filiale_id que celle fournie pour
     * l'utilisateur cree.
     *
     * @param  array<string, mixed>  $donnees
     */
    public function creer(array $donnees, Utilisateur $auteur): Utilisateur
    {
        if (! empty($donnees['equipe_id'])) {
            $equipe = Equipe::query()->find($donnees['equipe_id']);

            if ($equipe === null || $equipe->filiale_id !== ($donnees['filiale_id'] ?? null)) {
                throw new EquipeHorsFiliale;
            }
        }

        $donnees['created_by'] = $auteur->getKey();
        $donnees['updated_by'] = $auteur->getKey();

        // BUG-L1-03 : refresh() obligatoire pour relire le DEFAULT PostgreSQL
        // de actif, sans quoi la reponse 201 rend actif=null (voir
        // ServiceFiliale::creer pour la meme cause).
        $utilisateur = Utilisateur::query()->create($donnees)->refresh();

        $this->journal->enregistrer(
            utilisateurId: $auteur->getKey(),
            action: 'creation_utilisateur',
            objetType: Utilisateur::class,
            objetId: $utilisateur->getKey(),
            avant: null,
            apres: ['filiale_id' => $utilisateur->filiale_id, 'equipe_id' => $utilisateur->equipe_id, 'email' => $utilisateur->email],
            ip: null,
        );

        return $utilisateur;
    }

    /**
     * @param  array<string, mixed>  $donnees
     */
    public function modifier(Utilisateur $cible, array $donnees, Utilisateur $auteur): Utilisateur
    {
        if (array_key_exists('equipe_id', $donnees) && $donnees['equipe_id'] !== null) {
            $equipe = Equipe::query()->find($donnees['equipe_id']);
            $filialeCible = $donnees['filiale_id'] ?? $cible->filiale_id;

            if ($equipe === null || $equipe->filiale_id !== $filialeCible) {
                throw new EquipeHorsFiliale;
            }
        }

        $avant = $cible->only(['filiale_id', 'equipe_id', 'nom', 'prenom', 'email', 'fonction']);

        $donnees['updated_by'] = $auteur->getKey();

        $cible->fill($donnees)->save();

        $this->journal->enregistrer(
            utilisateurId: $auteur->getKey(),
            action: 'modification_utilisateur',
            objetType: Utilisateur::class,
            objetId: $cible->getKey(),
            avant: $avant,
            apres: $cible->only(['filiale_id', 'equipe_id', 'nom', 'prenom', 'email', 'fonction']),
            ip: null,
        );

        return $cible->refresh();
    }

    /**
     * US-15, CA-13 — assemble exactement ce que le futur endpoint
     * GET /moi doit renvoyer : profil, role, filiale, perimetre, modules
     * actifs. N'inclut JAMAIS le mot de passe (le modele le cache par
     * defaut, `only()` ne le demande de toute facon pas).
     *
     * @return array{utilisateur: array<string, mixed>, roles: list<string>, filiale_id: int|null, equipe_id: int|null, perimetre: list<int>, modules_actifs: list<string>}
     */
    public function profil(Utilisateur $utilisateur, ActivationModule $modules): array
    {
        return [
            'utilisateur' => $utilisateur->only([
                'id', 'nom', 'prenom', 'email', 'telephone', 'fonction',
                'taux_remise_max', 'actif', 'derniere_connexion_at',
            ]),
            'roles' => $utilisateur->getRoleNames()->values()->all(),
            'filiale_id' => $utilisateur->filiale_id,
            'equipe_id' => $utilisateur->equipe_id,
            'perimetre' => $utilisateur->filialesAutorisees(),
            'modules_actifs' => $modules->modulesActifsPour($utilisateur),
        ];
    }
}
