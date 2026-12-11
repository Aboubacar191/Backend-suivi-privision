<?php

namespace Modules\Suivi\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Core\Http\Resources\ContactResumeResource;
use Modules\Suivi\Models\SpectreDecision;
use Modules\Suivi\Models\SpectrePiste;

/**
 * Mission BACKEND-L3c2 — API-L3 components.schemas.LigneSpectre. Forme
 * COMMUNE a suivi_spectre_decision (tiers) et suivi_spectre_piste (piste) :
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
 * fonction_decisionnelle est projetee ICI, EN LIGNE, plutot que deleguee a
 * Modules\Core\Http\Resources\ReferentielResumeResource (demande directe,
 * hors maquette : ecran du spectre affichant le CODE court — PCA, DG, DF,
 * DSI... — a la place du libelle complet) : ReferentielResumeResource
 * projette AUSSI categorie_solution (Modules\Suivi\Http\Resources\
 * SolutionExistanteResource, ArticleResource), origine_contact, motif_perte
 * et type_activite, AUCUN d'eux ne portant de colonne code. Ajouter 'code'
 * a ReferentielResumeResource l'aurait fait apparaitre (a null) dans TOUTES
 * ces reponses, ce qui n'est demande nulle part et aurait ete un
 * elargissement de contrat non sollicite. La projection {id, libelle, code}
 * ci-dessous reste une liste BLANCHE stricte (CLAUDE.md § 4), limitee a ce
 * seul usage.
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
            'fonction_decisionnelle' => [
                'id' => $this->fonctionDecisionnelle->id,
                'libelle' => $this->fonctionDecisionnelle->libelle,
                'code' => $this->fonctionDecisionnelle->code,
            ],
            'contact' => $this->contact === null ? null : new ContactResumeResource($this->contact),
            'poids' => $this->poids,
        ];
    }
}
