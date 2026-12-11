<?php

namespace Modules\Core\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Core\Models\Piste;

/**
 * API-L2 components.schemas.PisteResume — AJOUT DU 08/10/2026 (ecran Devis,
 * liste globale, ecran 80). Projection courte d'une piste
 * (Modules\Core\Models\Piste), utilisee UNIQUEMENT pour rattacher un devis
 * (Devis.piste) sans rendre la fiche complete de la piste (CLAUDE.md § 4,
 * liste blanche).
 *
 * MEME NOM, MEME FORME que PisteResume d'API-L3 (Suivi\Http\Resources) et
 * d'API-L5 (Pilotage\Http\Resources), mais classe PROPRE a Core : un module
 * ne reference que Core et lui-meme, et Core ne reference ni Suivi ni
 * Pilotage (CLAUDE.md) — cette classe ne peut donc PAS importer l'une des
 * deux autres, meme si leur forme est voisine. La duplication est
 * volontaire (meme raisonnement que la duplication deja actee entre Suivi
 * et Pilotage), pas un oubli de factorisation.
 *
 * La relation piste.tiers est TOUJOURS chargee par Modules\Core\Http\
 * Controllers\DevisController (eager-load groupe, with('piste.tiers')
 * resolu en with(['piste.tiers'])) avant construction : cette Resource ne
 * requete jamais la base, condition de l'absence de N+1 sur une page de
 * devis.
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
            'tiers' => $this->whenLoaded('tiers', fn () => new TiersResumeResource($this->tiers)),
        ];
    }
}
