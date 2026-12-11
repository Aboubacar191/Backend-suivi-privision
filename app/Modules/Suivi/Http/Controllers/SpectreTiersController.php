<?php

namespace Modules\Suivi\Http\Controllers;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Core\Http\Controllers\ControllerAbstrait;
use Modules\Core\Models\Tiers;
use Modules\Suivi\Http\Requests\EcritureSpectreRequest;
use Modules\Suivi\Http\Resources\LigneSpectreResource;
use Modules\Suivi\Models\SpectreDecision;
use Modules\Suivi\Services\SpectreTiers;

/**
 * API-L3 tag Spectre — GET/PUT /suivi/tiers/{id}/spectre, RG-07, RG-08.
 * Controleur MINCE : delegue integralement a Modules\Suivi\Services\
 * SpectreTiers::remplacer (deja livre, jamais reecrit) et a SpectrePolicy
 * (deja livree, via Modules\Suivi\Contracts\SpectreAccessible). Aucune
 * requete au-dela de la LECTURE des lignes (meme convention que
 * AffectationCompteController::index).
 *
 * RG-08 : ce PUT N'EMET AUCUN EVENEMENT et ne touche jamais
 * suivi_spectre_piste — SpectreTiers::remplacer ne connait que
 * suivi_spectre_decision, la piste vit sa vie propre des sa creation.
 */
class SpectreTiersController extends ControllerAbstrait
{
    public function __construct(private readonly SpectreTiers $service) {}

    public function show(Request $request, int $id): JsonResponse
    {
        $tiers = Tiers::query()->findOrFail($id);

        $this->authorize('view', $this->spectreAccessible($tiers));

        return response()->json(['data' => LigneSpectreResource::collection($this->lignes($tiers))]);
    }

    public function remplacer(EcritureSpectreRequest $request, int $id): JsonResponse
    {
        $tiers = Tiers::query()->findOrFail($id);

        $this->authorize('update', $this->spectreAccessible($tiers));

        $this->service->remplacer(
            $tiers,
            $request->validated('lignes', []),
            $this->utilisateurCourant($request),
        );

        return response()->json(['data' => LigneSpectreResource::collection($this->lignes($tiers))]);
    }

    /**
     * Instance NON PERSISTEE, meme patron que
     * Modules\Core\Http\Controllers\ModuleFilialeController::show (« new
     * ModuleFiliale(['filiale_id' => ...]) ») : SpectrePolicy n'a besoin que
     * de tiers_id et filiale_id (Modules\Suivi\Models\Concerns\
     * AccessibleParTiersCommercial ne lit que ces deux attributs et la
     * relation tiers_id -> AffectationCompte/Piste), jamais d'une ligne de
     * spectre existante.
     */
    private function spectreAccessible(Tiers $tiers): SpectreDecision
    {
        return new SpectreDecision(['tiers_id' => $tiers->getKey(), 'filiale_id' => $tiers->filiale_id]);
    }

    /**
     * @return Collection<int, SpectreDecision>
     */
    private function lignes(Tiers $tiers): Collection
    {
        return SpectreDecision::query()
            ->where('tiers_id', $tiers->getKey())
            ->with(['fonctionDecisionnelle', 'contact'])
            ->get();
    }
}
