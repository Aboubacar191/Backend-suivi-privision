<?php

namespace Modules\Core\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Modules\Core\Http\Requests\ConnexionRequest;
use Modules\Core\Http\Requests\MotDePasseOublieRequest;
use Modules\Core\Http\Requests\MotDePasseReinitialisationRequest;
use Modules\Core\Http\Resources\AccuseReceptionResource;
use Modules\Core\Http\Resources\ReponseConnexionResource;
use Modules\Core\Services\Authentification;
use Modules\Core\Services\ServiceProfil;

/**
 * API-L1 tag Authentification — US-11, EF-1.5, CA-11, CA-12. Aucune regle
 * de gestion ici : tout est delegue a Modules\Core\Services\Authentification
 * (livre, non modifie).
 */
class AuthController extends ControllerAbstrait
{
    public function __construct(
        private readonly Authentification $authentification,
        private readonly ServiceProfil $profil,
    ) {}

    public function connexion(ConnexionRequest $request): JsonResponse
    {
        $resultat = $this->authentification->connecter(
            $request->string('email')->toString(),
            $request->string('mot_de_passe')->toString(),
            $request->ip(),
        );

        $expiration = (int) config('sanctum.expiration', 480);

        return (new ReponseConnexionResource([
            'jeton' => $resultat->jeton->plainTextToken,
            'expire_at' => now()->addMinutes($expiration),
            'profil' => $this->profil->pour($resultat->utilisateur),
        ]))->response();
    }

    public function deconnexion(Request $request): Response
    {
        $this->authentification->deconnecter($this->utilisateurCourant($request), $request->ip());

        return response()->noContent();
    }

    public function motDePasseOublie(MotDePasseOublieRequest $request): JsonResponse
    {
        $this->authentification->demanderReinitialisation($request->string('email')->toString());

        return (new AccuseReceptionResource([
            'message' => "Si un compte correspond a cette adresse, un lien vient d'etre envoye.",
        ]))->response()->setStatusCode(202);
    }

    /**
     * @throws ValidationException
     */
    public function motDePasseReinitialisation(MotDePasseReinitialisationRequest $request): JsonResponse
    {
        $reussi = $this->authentification->reinitialiser(
            $request->string('email')->toString(),
            $request->string('jeton_reinitialisation')->toString(),
            $request->string('mot_de_passe')->toString(),
        );

        if (! $reussi) {
            // API-L1 : « un jeton invalide ou expire rend 422 sans preciser
            // laquelle des deux causes s'applique » — meme message pour les
            // deux, sous une cle neutre.
            throw ValidationException::withMessages([
                'jeton_reinitialisation' => ['Ce lien de reinitialisation est invalide ou a expire.'],
            ]);
        }

        return (new AccuseReceptionResource([
            'message' => 'Mot de passe redefini. Toutes les sessions ont ete deconnectees.',
        ]))->response();
    }

    /**
     * Changement de mot de passe par l'utilisateur authentifie (PUT /auth/mot-de-passe).
     *
     * @throws ValidationException
     */
    public function changerMotDePasse(Request $request): JsonResponse
    {
        $donnees = $request->validate([
            'mot_de_passe_actuel' => ['required', 'string'],
            'mot_de_passe' => ['required', 'string', 'min:8', 'confirmed'],
        ]);

        $utilisateur = $this->utilisateurCourant($request);

        if (! Hash::check($donnees['mot_de_passe_actuel'], $utilisateur->password)) {
            throw ValidationException::withMessages([
                'mot_de_passe_actuel' => ['Le mot de passe actuel est incorrect.'],
            ]);
        }

        $utilisateur->forceFill(['password' => $donnees['mot_de_passe']])->save();

        return (new AccuseReceptionResource([
            'message' => 'Mot de passe modifie avec succes.',
        ]))->response();
    }
}
