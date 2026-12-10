<?php

namespace Modules\Pilotage\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Modules\Core\Http\Controllers\ControllerAbstrait;
use Modules\Pilotage\Http\Requests\EcritureBaremeEntreeRequest;
use Modules\Pilotage\Http\Resources\BaremeResource;
use Modules\Pilotage\Models\BaremeEntree;
use Modules\Pilotage\Services\VersionBareme;

/**
 * API-L5 tag « Baremes » — POST /pilotage/baremes/entree (EF-P3.1, EF-P3.2,
 * EF-P3.3). Controleur MINCE : delegue integralement a
 * Pilotage\Services\VersionBareme::creerBrouillon (deja livre, jamais
 * reecrit) et a BaremeEntreePolicy (deja livree). traduireConflitUnicite()
 * vient de ControllerAbstrait (TraduitConflitsBaseDeDonnees deja applique
 * la, pas de second `use` necessaire ici).
 */
class BaremeEntreeController extends ControllerAbstrait
{
    public function __construct(private readonly VersionBareme $service) {}

    public function store(EcritureBaremeEntreeRequest $request): JsonResponse
    {
        $this->authorize('create', BaremeEntree::class);

        $auteur = $this->utilisateurCourant($request);

        // M-07 (audit Pilotage du 2026-12-10) : uq_bareme_entree_version
        // (index unique filiale_id+version) protegeait deja l'integrite,
        // mais aucun controleur Pilotage ne traduisait sa violation — deux
        // creations simultanees de brouillon pour la meme filiale
        // remontaient en 500 au lieu d'un conflit metier.
        $bareme = $this->traduireConflitUnicite(
            fn () => $this->service->creerBrouillon(
                (int) $auteur->filiale_id,
                $auteur,
                $request->validated('etapes'),
            ),
            'version_concurrente',
            'Une autre version de ce bareme vient d\'etre creee pour cette filiale. Rechargez la page et reessayez.',
        );

        $bareme->load(['etapes', 'auteur']);

        return (new BaremeResource($bareme))->response()->setStatusCode(201);
    }
}
