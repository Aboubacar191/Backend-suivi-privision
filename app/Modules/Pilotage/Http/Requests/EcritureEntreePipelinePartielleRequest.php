<?php

namespace Modules\Pilotage\Http\Requests;

use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;
use Modules\Core\Models\Piste;
use Modules\Pilotage\Models\LigneOffre;

/**
 * API-L5 PATCH /pilotage/pistes/{id}/entree, schema
 * EcritureEntreePipelinePartielle (RG-P02, RG-P11, EF-P5.3). LISTE BLANCHE
 * DU GEL RG-P04 : SEULS ligne_offre_id et montant_estime sont acceptes. Les
 * six colonnes figees SANS EXCEPTION (piste_id, bareme_id, etape_bareme_id,
 * concurrence_a_entree, plafond, date_entree) et probabilite_base (derogation
 * a SA PROPRE ROUTE, PATCH .../entree/base) sont TOUTES 'prohibited' :
 * 'entree_figee' N'EST PAS publie sur ce chemin car aucune colonne gelee
 * n'y est atteignable — si ce code apparaissait ici, la liste blanche
 * aurait ete elargie par erreur (bug bloquant, cf. mission).
 */
class EcritureEntreePipelinePartielleRequest extends FormRequest
{
    /** @var list<string> */
    private const CHAMPS_MODIFIABLES = ['ligne_offre_id', 'montant_estime'];

    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'ligne_offre_id' => ['sometimes', 'integer', 'min:1', $this->regleLigneOffreDeLaFiliale()],
            'montant_estime' => ['sometimes', 'integer', 'min:0'],

            'probabilite_base' => ['prohibited'],
            'plafond' => ['prohibited'],
            'etape_bareme_id' => ['prohibited'],
            'bareme_id' => ['prohibited'],
            'concurrence' => ['prohibited'],
            'concurrence_a_entree' => ['prohibited'],
            'date_entree' => ['prohibited'],
            'piste_id' => ['prohibited'],
            'filiale_id' => ['prohibited'],
            'corrige_par' => ['prohibited'],
            'motif_correction' => ['prohibited'],
            'id' => ['prohibited'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $presents = array_intersect(array_keys($this->all()), self::CHAMPS_MODIFIABLES);

            if ($presents === []) {
                $validator->errors()->add('corps', 'Le corps ne peut pas etre vide : au moins un champ doit etre fourni.');
            }
        });
    }

    private function regleLigneOffreDeLaFiliale(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            $piste = $this->pisteCiblee();

            if ($piste === null || ! is_numeric($value)) {
                return;
            }

            $existe = LigneOffre::query()->where('id', (int) $value)->where('filiale_id', $piste->filiale_id)->exists();

            if (! $existe) {
                $fail("La ligne d'offre selectionnee n'existe pas dans cette filiale.");
            }
        };
    }

    private function pisteCiblee(): ?Piste
    {
        $id = $this->route('id');

        if ($id === null) {
            return null;
        }

        return Piste::query()->find($id);
    }
}
