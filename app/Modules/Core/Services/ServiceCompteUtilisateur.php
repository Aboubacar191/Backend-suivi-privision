<?php

namespace Modules\Core\Services;

use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Modules\Core\Models\Utilisateur;

/**
 * EF-1.3, EF-1.5, US-12 — orchestre la creation/modification d'un compte
 * AUTOUR de Modules\Core\Services\ServiceUtilisateur (livre, non modifie),
 * pour les deux besoins que ce dernier ne couvre pas :
 *
 *  1. EcritureUtilisateur ne transmet aucun mot de passe (EF-1.5, « decision
 *     deliberee ») : core.utilisateur.password est pourtant NOT NULL. Ce
 *     service genere donc un mot de passe ALEATOIRE INUTILISABLE (jamais
 *     communique) avant d'appeler ServiceUtilisateur::creer(), puis envoie
 *     le lien de definition via le meme canal que la reinitialisation
 *     (Password::sendResetLink, reutilise par symetrie avec
 *     Modules\Core\Services\Authentification::demanderReinitialisation()).
 *  2. 'roles' n'est pas une colonne fillable de core.utilisateur (les roles
 *     vivent dans les tables spatie, ADR-L1-06.consequence_sur_spatie) :
 *     ServiceUtilisateur::creer()/modifier() l'ignorent silencieusement.
 *     Ce service appelle syncRoles() explicitement, apres coup.
 *
 * NOUVEAU en mission S4c — a signaler au tech-lead : sans ce service,
 * POST /utilisateurs echouerait des le premier appel (contrainte NOT NULL
 * sur password) et aucun role ne serait jamais attribue.
 */
class ServiceCompteUtilisateur
{
    public function __construct(private readonly ServiceUtilisateur $serviceUtilisateur) {}

    /**
     * @param  array<string, mixed>  $donnees
     * @param  list<string>  $roles
     */
    public function creer(array $donnees, array $roles, Utilisateur $auteur): Utilisateur
    {
        $donnees['password'] = Str::random(48);

        $utilisateur = $this->serviceUtilisateur->creer($donnees, $auteur);
        $utilisateur->syncRoles($roles);

        // EF-1.5 : « un lien de reinitialisation est envoye a l'interesse ».
        Password::sendResetLink(['email' => $utilisateur->email]);

        return $utilisateur;
    }

    /**
     * @param  array<string, mixed>  $donnees
     * @param  list<string>|null  $roles  null : roles inchanges (absent du corps PATCH)
     */
    public function modifier(Utilisateur $cible, array $donnees, ?array $roles, Utilisateur $auteur): Utilisateur
    {
        $utilisateur = $this->serviceUtilisateur->modifier($cible, $donnees, $auteur);

        if ($roles !== null) {
            $utilisateur->syncRoles($roles);
        }

        return $utilisateur;
    }
}
