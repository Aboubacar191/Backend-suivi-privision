<?php

namespace Modules\Suivi\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Core\Http\Controllers\ControllerAbstrait;
use Modules\Core\Models\Piste;
use Modules\Suivi\Http\Resources\CouverturePisteResource;
use Modules\Suivi\Models\SpectrePiste;
use Modules\Suivi\Services\CouvertureDecisionnelle;

/**
 * API-L3 tag Spectre — GET /suivi/pistes/{id}/couverture, RG-09, ADR-L3-03,
 * ARB-L3-04. Controleur MINCE : delegue le CALCUL a
 * Modules\Suivi\Services\CouvertureDecisionnelle::detailPourPiste() (deja
 * livre, UNE SEULE requete d'agregation, signature inchangee) — aucun
 * numerateur ni denominateur n'est recalcule ici.
 *
 * AUCUN STOCKAGE (API-L3) : recalculee a chaque lecture, sous le Global
 * Scope de filiale applique par SpectrePiste::query() dans le service.
 *
 * AUTORISATION : API-L3 ne nomme aucun fichier de Policy pour cette
 * operation (403 generique, $ref Err403 — a la difference de toutes les
 * autres operations de ce contrat qui nomment leur Policy). La couverture
 * EST le RG-09 du spectre de LA PISTE (RG-08 : « le droit sur un spectre
 * derive de la piste qui le porte », ADR-L3-06) : reutilise donc
 * SpectrePolicy::view sur une instance NON PERSISTEE de
 * Modules\Suivi\Models\SpectrePiste, exactement le meme perimetre que
 * GET /suivi/pistes/{id}/spectre — la vue qu'elle synthetise. Aucune
 * nouvelle classe de Policy n'est creee pour ce seul besoin.
 */
class CouvertureController extends ControllerAbstrait
{
    public function __construct(private readonly CouvertureDecisionnelle $service) {}

    public function show(Request $request, int $id): JsonResponse
    {
        $piste = Piste::query()->findOrFail($id);

        $this->authorize('view', new SpectrePiste(['piste_id' => $piste->getKey(), 'filiale_id' => $piste->filiale_id]));

        $detail = $this->service->detailPourPiste($piste->getKey());

        return (new CouverturePisteResource($detail))->response();
    }
}
