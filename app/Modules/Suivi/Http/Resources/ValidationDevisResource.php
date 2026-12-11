<?php

namespace Modules\Suivi\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Core\Http\Resources\UtilisateurResumeResource;
use Modules\Suivi\Models\ValidationDevis;

/**
 * API-L4 components.schemas.ValidationDevis — une ligne du circuit de
 * validation (suivi_validation_devis). RG-31.
 *
 * motif_declenchement EST STOCKE EN BASE COMME UNE CHAINE DE CODES SEPARES
 * PAR DES VIRGULES (varchar(255) NOT NULL) et PUBLIE ICI COMME UN TABLEAU
 * (API-L4) : une chaine a decouper cote client serait une invitation a
 * l'analyse approximative. Jamais vide (ControleRemise ne cree une ligne
 * que si au moins un motif est constate).
 *
 * valideur vaut null EXACTEMENT quand decision vaut 'en_attente' (CHECK en
 * base) : aucune requete supplementaire n'est emise dans ce cas, une
 * relation BelongsTo dont la cle etrangere est null ne charge rien
 * (Illuminate\Database\Eloquent\Relations\BelongsTo::getResults()).
 *
 * La relation `valideur` DOIT etre chargee par l'appelant quand elle est
 * susceptible d'etre non nulle (liste de plusieurs lignes decidees) — aucune
 * requete ici en dehors de ce cas.
 *
 * `createur` — NON NUL EN PRATIQUE, MAIS PAR GARANTIE APPLICATIVE, PAS PAR
 * CONTRAINTE DE BASE (DIVERGENCE CONSTATEE A LA LECTURE, A SIGNALER) :
 * suivi_validation_devis.created_by EST EN REALITE NULLABLE cote migration
 * (database/migrations/suivi/2026_09_18_000300_..., aucun NOT NULL, aucun
 * CHECK equivalent a chk_validation_devis_coherence_decision pour ce
 * champ) — contrairement a ce qu'un lecteur pourrait supposer par analogie
 * avec motif_declenchement (NOT NULL, lui, et verifie par CHECK). LA SEULE
 * GARANTIE REELLE : Modules\Suivi\Services\CircuitValidationDevis, SEUL
 * ecrivain de cette table, refuse tout devis dont created_by est null
 * AVANT de creer la moindre ligne (409 'devis_sans_auteur', methode
 * soumettre()) — aucune ligne n'est donc JAMAIS creee avec un created_by
 * null PAR CE CHEMIN. Ce DTO s'appuie sciemment sur cet invariant
 * APPLICATIF et NON sur un CHECK de base : un acces direct par
 * artisan tinker, un seed ou un correctif SQL a chaud pourrait le violer
 * sans qu'aucune contrainte ne s'y oppose. MEME DISCIPLINE DE CHARGEMENT
 * ANTICIPE que `valideur` : la relation `createur` DOIT etre chargee par
 * l'appelant (Modules\Suivi\Http\Controllers\ValidationDevisController),
 * jamais interrogee ici.
 *
 * @mixin ValidationDevis
 */
class ValidationDevisResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'devis_id' => $this->devis_id,
            'niveau' => $this->niveau,
            'decision' => $this->decision,
            'valideur' => $this->valideur === null ? null : new UtilisateurResumeResource($this->valideur),
            'createur' => new UtilisateurResumeResource($this->createur),
            'commentaire' => $this->commentaire,
            'motif_declenchement' => $this->motifsDeclenchementEnTableau(),
            'decide_at' => $this->decide_at?->toJSON(),
            'created_at' => $this->created_at?->toJSON(),
            'updated_at' => $this->updated_at?->toJSON(),
        ];
    }

    /**
     * @return list<string>
     */
    private function motifsDeclenchementEnTableau(): array
    {
        return array_values(array_filter(array_map(
            static fn (string $motif): string => trim($motif),
            explode(',', (string) $this->motif_declenchement)
        ), static fn (string $motif): bool => $motif !== ''));
    }
}
