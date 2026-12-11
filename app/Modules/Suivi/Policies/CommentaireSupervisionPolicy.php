<?php

namespace Modules\Suivi\Policies;

use Modules\Core\Models\Piste;
use Modules\Core\Models\Utilisateur;
use Modules\Core\Policies\Concerns\RolesCumules;

/**
 * Mission BACKEND-suivi (13/10/2026), Partie 2 — suivi_commentaire_supervision
 * (EF-13.1 non numerotee). Enregistree sur CommentaireSupervision::class
 * (Modules\Suivi\SuiviServiceProvider::enregistrerPolicies()) ALORS QUE SES
 * DEUX METHODES OPERENT SUR LA PISTE PARENTE (Modules\Core\Models\Piste) :
 * MEME PATRON QUE LigneDevisPolicy sur Devis (ARCHI-L4 § ADR-L4-08, voir son
 * commentaire dans SuiviServiceProvider) — c'est le marqueur de classe
 * attendu par Gate::authorize('ability', [CommentaireSupervision::class,
 * $piste]), pas le type du second argument.
 *
 * AUCUN update()/delete() : journal append-only (RG-22), aucun bouton
 * d'edition ni de suppression dans la maquette 56.
 */
class CommentaireSupervisionPolicy
{
    /**
     * GET /pistes/{id}/commentaires-supervision — « TOUT role qui peut deja
     * VOIR la piste concernee » : MEME ENSEMBLE, BRANCHE POUR BRANCHE, que
     * Modules\Core\Policies\PistePolicy::view() (VERIFIE LIGNE A LIGNE AVANT
     * D'ETRE RECOPIE ICI, 13/10/2026, PAS SUPPOSE) — commercial porteur ou
     * co-commercial (Piste::estCoCommercial(), methode PARTAGEE du modele,
     * jamais reimplementee), responsable_commercial de l'equipe
     * (Piste::releveDeLequipe()), dg_filiale de la filiale, dirigeant_groupe
     * EN SUPERVISION (Utilisateur::superviseFiliale()), admin_groupe JAMAIS
     * — PistePolicy::view() le lui refuse DEJA sur le contenu commercial
     * ('admin_groupe' => false, confirme a la lecture le 13/10/2026), un
     * commentaire de supervision n'y fait pas exception.
     *
     * AUCUN view(Utilisateur, CommentaireSupervision) distinct : il n'existe
     * aucune route de lecture d'UN SEUL commentaire (seulement la liste
     * complete d'une piste), donc aucune autorisation unitaire a poser.
     */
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

    /**
     * POST /pistes/{id}/commentaires-supervision — dirigeant_groupe SEUL, ET
     * SEULEMENT SI $utilisateur->superviseFiliale($piste->filiale_id) est
     * vrai : MEME METHODE DEJA UTILISEE PAR PistePolicy/DevisPolicy/
     * TiersPolicy/ActivitePolicy pour ce role (ADR-L1-11), REUTILISEE TELLE
     * QUELLE, jamais reinventee. AUCUNE AUTRE BRANCHE : ni commercial, ni
     * responsable_commercial, ni dg_filiale, ni admin_groupe ne publient de
     * commentaire de supervision — la fonctionnalite n'existe que pour ce
     * role (son nom meme l'affirme), et la maquette 56 ne presente ce
     * formulaire qu'a lui.
     */
    public function create(Utilisateur $utilisateur, Piste $piste): bool
    {
        return RolesCumules::unAuMoins($utilisateur, fn (string $role): bool => match ($role) {
            'dirigeant_groupe' => $utilisateur->superviseFiliale($piste->filiale_id),
            default => false,
        });
    }
}
