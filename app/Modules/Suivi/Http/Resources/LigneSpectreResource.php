<?php

namespace Modules\Suivi\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Core\Http\Resources\ContactResumeResource;
use Modules\Core\Http\Resources\ReferentielResumeResource;
use Modules\Suivi\Models\SpectreDecision;
use Modules\Suivi\Models\SpectrePiste;

/**
 * Mission BACKEND-L3c2 — API-L3 components.schemas.LigneSpectre. Forme
 * COMMUNE a suivi.spectre_decision (tiers) et suivi.spectre_piste (piste) :
 * les deux modeles portent les memes colonnes utiles (fonction_decisionnelle
 * relation, contact relation nullable, poids) et se lisent avec le MEME DTO
 * cote client — API-L3 le dit explicitement (« les deux tables n'ont AUCUNE
 * cle etrangere entre elles, RG-08 : l'identite de forme n'est pas une
 * identite de donnees »). Liste BLANCHE stricte (CLAUDE.md § 4).
 *
 * contact est NULL AUTORISE (une fonction decisionnelle peut etre identifiee
 * sans que la personne le soit) : jamais traduit en "0" ni omis.
 *
 * Relations fonctionDecisionnelle/contact TOUJOURS chargees par le
 * controleur (with()) avant construction : aucune requete ici.
 *
 * @mixin SpectreDecision|SpectrePiste
 */
class LigneSpectreResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'fonction_decisionnelle' => new ReferentielResumeResource($this->fonctionDecisionnelle),
            'contact' => $this->contact === null ? null : new ContactResumeResource($this->contact),
            'poids' => $this->poids,
        ];
    }
}
