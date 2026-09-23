<?php

namespace Modules\Suivi\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Modules\Core\Http\Controllers\ControllerAbstrait;
use Modules\Core\Models\Devis;
use Modules\Suivi\Http\Controllers\Concerns\ConstruitTotauxDevis;
use Modules\Suivi\Http\Requests\VersionDevisRequest;
use Modules\Suivi\Http\Resources\DevisResumeResource;
use Modules\Suivi\Models\LigneDevis as LigneDevisModele;
use Modules\Suivi\Services\CalculDevis;
use Modules\Suivi\Services\VersionDevis as VersionDevisService;

/**
 * API-L4 tag « Document » — POST /suivi/devis/{id}/version. RG-14, RG-33.
 * Controleur MINCE : delegue integralement a Modules\Suivi\Services\
 * VersionDevis (copie par valeurs, source -> 'remplace', UNE transaction)
 * et a Modules\Suivi\Policies\LigneDevisPolicy::update — MEME PROFIL DE
 * DROIT que le PUT des lignes (commercial auteur, responsable_commercial
 * equipe, dg_filiale filiale, AUCUNE branche dirigeant_groupe : RG-06,
 * versionner est une ecriture), reutilisee plutot que dupliquee (ADR-L4-08
 * n'introduit pas de cinquieme Policy pour cette seule operation).
 *
 * AUCUN CORPS DE REQUETE (VersionDevisRequest).
 */
class VersionDevisController extends ControllerAbstrait
{
    use ConstruitTotauxDevis;

    public function __construct(
        private readonly VersionDevisService $service,
        private readonly CalculDevis $calculDevis,
    ) {}

    public function store(VersionDevisRequest $request, int $id): JsonResponse
    {
        $devisSource = Devis::query()
            ->with(['piste.affectationsActives.utilisateur:id,equipe_id'])
            ->findOrFail($id);

        $this->authorize('update', [LigneDevisModele::class, $devisSource]);

        $nouveauDevis = $this->service->creer($devisSource, $this->utilisateurCourant($request));

        $nouveauDevis->loadMissing('createur');
        $lignes = $this->lignesTrieesAvecArticle($nouveauDevis);
        $totaux = $this->totauxAvecVentilation($nouveauDevis, $lignes, $this->calculDevis);

        return (new DevisResumeResource($nouveauDevis, $totaux))->response()->setStatusCode(201);
    }
}
