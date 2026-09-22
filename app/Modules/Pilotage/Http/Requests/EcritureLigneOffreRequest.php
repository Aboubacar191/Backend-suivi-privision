<?php

namespace Modules\Pilotage\Http\Requests;

use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\DB;
use Modules\Core\Http\Requests\Concerns\ValideExistenceDeTable;
use Modules\Core\Models\CategorieSolution;
use Modules\Pilotage\Http\Requests\Concerns\ValideChaineNonVide;

/**
 * API-L5 POST /pilotage/lignes-offre, schema EcritureLigneOffre (EF-P2.1).
 * filiale_id N'EST JAMAIS ACCEPTE : il est derive du contexte par le
 * controleur (Modules\Core\Models\Concerns\AppartientAFiliale renseigne
 * filiale_id a la creation quand l'appelant ne l'a pas fourni).
 *
 * 422 DE FORME UNIQUEMENT SUR CETTE ROUTE (voir description de l'operation
 * dans API-L5) : aucun code metier n'est publie sur la creation d'une ligne
 * d'offre.
 */
class EcritureLigneOffreRequest extends FormRequest
{
    use ValideChaineNonVide;
    use ValideExistenceDeTable;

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
            'libelle' => [
                'required', 'string', 'max:120',
                $this->regleNonVideApresTrim('Le libelle est obligatoire.'),
                $this->regleLibelleUniqueDansLaFiliale(),
            ],
            'description' => ['nullable', 'string', 'max:2000'],
            'ordre' => ['sometimes', 'integer', 'min:0', 'max:32767'],
            'actif' => ['sometimes', 'boolean'],
            'categories_solution_ids' => ['sometimes', 'array'],
            'categories_solution_ids.*' => [
                'integer', 'min:1', 'distinct',
                $this->regleExisteDansLePerimetre(CategorieSolution::class),
            ],
        ];
    }

    /**
     * EF-P2.1 : « Unique par filiale, insensible a la casse et aux espaces
     * de bord » (uq_ligne_offre_libelle). Un doublon est un 422 DE FORME
     * (regle unique), sans code metier.
     */
    private function regleLibelleUniqueDansLaFiliale(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            if (! is_string($value)) {
                return;
            }

            $filialeId = $this->user()?->filiale_id;

            if ($filialeId === null) {
                return;
            }

            $existe = DB::table('pilotage.ligne_offre')
                ->where('filiale_id', $filialeId)
                ->whereRaw('lower(btrim(libelle)) = lower(btrim(?))', [$value])
                ->exists();

            if ($existe) {
                $fail('Ce libelle est deja utilise dans cette filiale.');
            }
        };
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'libelle.required' => 'Le libelle est obligatoire.',
        ];
    }
}
