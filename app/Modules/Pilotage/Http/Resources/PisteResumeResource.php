<?php

namespace Modules\Pilotage\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Core\Http\Resources\TiersResumeResource;
use Modules\Core\Http\Resources\UtilisateurResumeResource;
use Modules\Core\Models\Piste;

/**
 * API-L5 components.schemas.PisteResume — projection courte d'une piste de
 * core (ARCHI-L5 conventions.ce_que_pilotage_a_le_droit_de_faire, point a :
 * pilotage LIT core par ses modeles Eloquent, core est proprietaire du
 * dictionnaire). DUPLIQUEE ICI (et non importee depuis
 * Modules\Suivi\Http\Resources\PisteResumeResource, qui porte le MEME
 * schema pour API-L3) : RGL0-04, verifie par
 * tests/Unit/Architecture/IsolationSuiviPilotageTest — un module ne
 * reference que Core et lui-meme, jamais un module frere, meme dans la
 * seule couche HTTP.
 *
 * @mixin Piste
 */
class PisteResumeResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'intitule' => $this->intitule,
            'statut' => $this->statut,
            'concurrence' => $this->concurrence,
            'tiers' => new TiersResumeResource($this->tiers),
            'porteur' => $this->porteur === null ? null : new UtilisateurResumeResource($this->porteur),
        ];
    }
}
