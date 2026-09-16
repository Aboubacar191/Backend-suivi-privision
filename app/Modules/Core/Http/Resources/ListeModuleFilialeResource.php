<?php

namespace Modules\Core\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Core\Models\Filiale;

/**
 * API-L1 components.schemas.ListeModuleFiliale — enveloppe { data, filiale }
 * ou data est TOUJOURS les deux modules (suivi, pilotage), jamais un
 * sous-ensemble (RGL1-02).
 *
 * $resource attendu : ['filiale' => Filiale, 'modules' => list<array{module:
 * string, actif: bool, modifie_at: ?string}>] — deja assemble par
 * Modules\Core\Services\ServiceModuleFiliale, cette classe ne fait que
 * projeter (CLAUDE.md § 4).
 */
class ListeModuleFilialeResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var Filiale $filiale */
        $filiale = $this->resource['filiale'];

        return [
            'data' => $this->resource['modules'],
            'filiale' => (new FilialeResumeResource($filiale))->toArray($request),
        ];
    }
}
