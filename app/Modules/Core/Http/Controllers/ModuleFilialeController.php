<?php

namespace Modules\Core\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Core\Http\Requests\DefinirModulesFilialeRequest;
use Modules\Core\Http\Resources\ListeModuleFilialeResource;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\ModuleFiliale;
use Modules\Core\Services\ServiceModuleFiliale;

/**
 * API-L1 tag Modules — GET/PUT /filiales/{id}/modules. US-14, RGL1-02,
 * CA-18.
 */
class ModuleFilialeController extends ControllerAbstrait
{
    public function __construct(private readonly ServiceModuleFiliale $service) {}

    public function index(Request $request, int $id): JsonResponse
    {
        $filiale = Filiale::query()->findOrFail($id);

        // ModuleFilialePolicy::view() lit filiale_id sur l'instance recue :
        // aucune ligne core_module_filiale n'existe forcement pour cette
        // filiale (ligne absente = inactif, RGL1-02), on construit donc une
        // instance TEMOIN non persistee, seule porteuse du filiale_id a
        // verifier.
        $this->authorize('view', new ModuleFiliale(['filiale_id' => $filiale->getKey()]));

        return (new ListeModuleFilialeResource([
            'filiale' => $filiale,
            'modules' => $this->service->etat($filiale),
        ]))->response();
    }

    public function update(DefinirModulesFilialeRequest $request, int $id): JsonResponse
    {
        $filiale = Filiale::query()->findOrFail($id);

        $this->authorize('gerer', ModuleFiliale::class);

        $modules = $this->service->definir(
            $filiale,
            $request->validated('modules'),
            $this->utilisateurCourant($request),
            $request->ip(),
        );

        return (new ListeModuleFilialeResource([
            'filiale' => $filiale,
            'modules' => $modules,
        ]))->response();
    }
}
