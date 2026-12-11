<?php

namespace Modules\Core\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Modules\Core\Http\Resources\ProfilUtilisateurResource;
use Modules\Core\Services\ServiceProfil;

/**
 * API-L1 tag Profil — US-15, CA-13. GET/PUT /moi.
 */
class ProfilController extends ControllerAbstrait
{
    public function __construct(private readonly ServiceProfil $profil) {}

    public function moi(Request $request): JsonResponse
    {
        return (new ProfilUtilisateurResource(
            $this->profil->pour($this->utilisateurCourant($request))
        ))->response();
    }

    public function mettreAJour(Request $request): JsonResponse
    {
        $utilisateur = $this->utilisateurCourant($request);

        $donnees = $request->validate([
            'nom' => ['sometimes', 'required', 'string', 'max:120'],
            'prenom' => ['sometimes', 'required', 'string', 'max:120'],
            'email' => [
                'sometimes',
                'required',
                'email',
                'max:255',
                Rule::unique('core_utilisateur', 'email')->ignore($utilisateur->getKey()),
            ],
            'telephone' => ['sometimes', 'nullable', 'string', 'max:40'],
            'fonction' => ['sometimes', 'nullable', 'string', 'max:120'],
        ]);

        $utilisateur->fill($donnees)->save();

        return (new ProfilUtilisateurResource(
            $this->profil->pour($utilisateur->refresh())
        ))->response();
    }
}
