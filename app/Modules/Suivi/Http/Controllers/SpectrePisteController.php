<?php

namespace Modules\Suivi\Http\Controllers;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Core\Http\Controllers\ControllerAbstrait;
use Modules\Core\Models\Piste;
use Modules\Suivi\Http\Requests\EcritureSpectreRequest;
use Modules\Suivi\Http\Resources\LigneSpectreResource;
use Modules\Suivi\Models\SpectrePiste as SpectrePisteModele;
use Modules\Suivi\Services\SpectrePiste as SpectrePisteService;

/**
 * API-L3 tag Spectre — GET/PUT /suivi/pistes/{id}/spectre, RG-07, RG-08,
 * RG-09. Controleur MINCE : delegue integralement a Modules\Suivi\Services\
 * SpectrePiste::remplacer (deja livre, jamais reecrit — publie
 * Modules\Core\Events\SpectreMisAJour APRES COMMIT, SI ET SEULEMENT SI la
 * couverture est definie, par Suivi\Services\PublicationCouverture) et a
 * SpectrePolicy (deja livree).
 *
 * RG-08 : ce PUT n'ecrit RIEN dans suivi.spectre_decision (le tiers) —
 * SpectrePiste::remplacer ne connait que suivi.spectre_piste.
 */
class SpectrePisteController extends ControllerAbstrait
{
    public function __construct(private readonly SpectrePisteService $service) {}

    public function show(Request $request, int $id): JsonResponse
    {
        $piste = Piste::query()->findOrFail($id);

        $this->authorize('view', $this->spectreAccessible($piste));

        return response()->json(['data' => LigneSpectreResource::collection($this->lignes($piste))]);
    }

    public function remplacer(EcritureSpectreRequest $request, int $id): JsonResponse
    {
        $piste = Piste::query()->findOrFail($id);

        $this->authorize('update', $this->spectreAccessible($piste));

        $this->service->remplacer(
            $piste,
            $request->validated('lignes', []),
            $this->utilisateurCourant($request),
        );

        return response()->json(['data' => LigneSpectreResource::collection($this->lignes($piste))]);
    }

    /**
     * Instance NON PERSISTEE (meme patron que SpectreTiersController) :
     * SpectrePolicy, via Modules\Suivi\Models\Concerns\
     * AccessibleParPisteCommercial, ne lit que la relation piste (derivee de
     * piste_id) et filiale_id.
     */
    private function spectreAccessible(Piste $piste): SpectrePisteModele
    {
        return new SpectrePisteModele(['piste_id' => $piste->getKey(), 'filiale_id' => $piste->filiale_id]);
    }

    /**
     * @return Collection<int, SpectrePisteModele>
     */
    private function lignes(Piste $piste): Collection
    {
        return SpectrePisteModele::query()
            ->where('piste_id', $piste->getKey())
            ->with(['fonctionDecisionnelle', 'contact'])
            ->get();
    }
}
