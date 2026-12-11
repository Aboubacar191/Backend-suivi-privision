<?php

namespace Modules\Core\Services;

use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\RateLimiter;
use Modules\Core\Exceptions\EchecAuthentification;
use Modules\Core\Exceptions\TropDeTentatives;
use Modules\Core\Models\Utilisateur;
use Modules\Core\Services\Resultats\ConnexionReussie;

/**
 * ARCHI-L1 § securite_authentification — US-11, CA-11, CA-12, RGL1-04.
 *
 * ADR-L1-05 : verrouillage sur RateLimiter Redis, deux limiteurs cumules
 * (compte sha1(email) et adresse IP), AUCUNE colonne d'echec sur
 * core_utilisateur. standards.identification_negative : un echec renvoie
 * TOUJOURS la meme exception, e-mail inconnu, mot de passe errone ou compte
 * inactif ne se distinguent jamais cote appelant.
 */
class Authentification
{
    private const MAX_TENTATIVES_COMPTE = 5;

    private const FENETRE_COMPTE_SECONDES = 900;

    private const MAX_TENTATIVES_IP = 60;

    private const FENETRE_IP_SECONDES = 900;

    public function __construct(private readonly JournalAudit $journal) {}

    /**
     * CA-11, CA-12 — les deux limiteurs sont verifies AVANT toute lecture de
     * core_utilisateur : un compte verrouille ne doit pas non plus servir de
     * moyen de sonder l'existence d'un e-mail.
     */
    public function connecter(string $email, string $motDePasse, ?string $ip): ConnexionReussie
    {
        $emailNormalise = mb_strtolower(trim($email));
        $cleCompte = 'connexion:compte:'.sha1($emailNormalise);
        $cleIp = 'connexion:ip:'.($ip ?? 'inconnue');

        $this->verifierLimiteurs($cleCompte, $cleIp);

        $utilisateur = Utilisateur::query()->whereRaw('lower(email) = ?', [$emailNormalise])->first();

        if ($utilisateur === null || ! Hash::check($motDePasse, $utilisateur->password) || ! $utilisateur->actif) {
            $this->enregistrerEchec($cleCompte, $cleIp, $utilisateur?->getKey(), $ip);

            throw new EchecAuthentification;
        }

        RateLimiter::clear($cleCompte);

        $jeton = $utilisateur->createToken('api');

        $utilisateur->forceFill(['derniere_connexion_at' => now()])->save();

        $this->journal->enregistrer(
            utilisateurId: $utilisateur->getKey(),
            action: 'connexion',
            objetType: null,
            objetId: null,
            avant: null,
            apres: null,
            ip: $ip,
        );

        return new ConnexionReussie($utilisateur, $jeton);
    }

    /**
     * CA-11, CA-12 — les deux limiteurs sont verifies AVANT toute lecture de
     * core_utilisateur : un compte verrouille ne doit pas non plus servir de
     * moyen de sonder l'existence d'un e-mail.
     */
    /**
     * Mission dev-backend (ecrans admin_groupe /filiales-groupe et
     * /utilisateurs, 15/10/2026, decision utilisateur explicite,
     * docs/decisions.md) — « comptes actuellement verrouilles » : LECTURE
     * SEULE du MEME limiteur Redis que connecter() (cle et seuil identiques,
     * AUCUNE DUPLICATION DE CONSTANTE), sans jamais y ecrire ni consommer de
     * tentative. Verifie le SEUL limiteur de compte (connexion:compte:...) :
     * le limiteur d'IP (connexion:ip:...) repond a une question differente
     * (une adresse IP, pas un compte) et n'a pas de sens pour un
     * recensement « par utilisateur ».
     */
    public function estVerrouille(string $email): bool
    {
        $cleCompte = 'connexion:compte:'.sha1(mb_strtolower(trim($email)));

        return RateLimiter::tooManyAttempts($cleCompte, self::MAX_TENTATIVES_COMPTE);
    }

    private function verifierLimiteurs(string $cleCompte, string $cleIp): void
    {
        if (RateLimiter::tooManyAttempts($cleCompte, self::MAX_TENTATIVES_COMPTE)) {
            throw new TropDeTentatives(RateLimiter::availableIn($cleCompte));
        }

        if (RateLimiter::tooManyAttempts($cleIp, self::MAX_TENTATIVES_IP)) {
            throw new TropDeTentatives(RateLimiter::availableIn($cleIp));
        }
    }

    private function enregistrerEchec(string $cleCompte, string $cleIp, ?int $utilisateurId, ?string $ip): void
    {
        RateLimiter::hit($cleCompte, self::FENETRE_COMPTE_SECONDES);
        RateLimiter::hit($cleIp, self::FENETRE_IP_SECONDES);

        $this->journal->enregistrer(
            utilisateurId: $utilisateurId,
            action: 'echec_connexion',
            objetType: null,
            objetId: null,
            avant: null,
            apres: null,
            ip: $ip,
        );
    }

    /**
     * PREREQUIS D'APPEL : $utilisateur doit porter le jeton Sanctum de la
     * requete courante (currentAccessToken()) — c'est-a-dire que cette
     * methode n'est appelee qu'apres authentification reussie par le garde
     * auth:sanctum, jamais independamment. C'est ce que documente
     * Laravel\Sanctum\HasApiTokens::currentAccessToken() (@return TToken,
     * non nullable) : le paquet suppose le meme prerequis.
     */
    public function deconnecter(Utilisateur $utilisateur, ?string $ip): void
    {
        $utilisateur->currentAccessToken()->delete();

        $this->journal->enregistrer($utilisateur->getKey(), 'deconnexion', null, null, null, null, $ip);
    }

    /**
     * standards.identification_negative — TOUJOURS le meme comportement
     * (202), e-mail connu ou non : cette methode n'a rien a rendre que
     * l'appelant puisse distinguer, elle ne fait que declencher l'envoi
     * quand le compte existe.
     */
    public function demanderReinitialisation(string $email): void
    {
        Password::sendResetLink(['email' => mb_strtolower(trim($email))]);
    }

    public function reinitialiser(string $email, string $jeton, string $motDePasse): bool
    {
        $statut = Password::reset(
            [
                'email' => mb_strtolower(trim($email)),
                'token' => $jeton,
                'password' => $motDePasse,
                'password_confirmation' => $motDePasse,
            ],
            function (Utilisateur $utilisateur) use ($motDePasse): void {
                $utilisateur->forceFill(['password' => $motDePasse])->save();
                // Coherent avec ADR-L1-08 : un changement de mot de passe
                // revoque les jetons existants, au meme titre qu'une
                // desactivation.
                $utilisateur->tokens()->delete();
            }
        );

        return $statut === Password::PASSWORD_RESET;
    }
}
