<?php

namespace Modules\Pilotage\Http\Requests;

use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Validator;
use Modules\Core\Http\Requests\Concerns\ValideExistenceDeTable;
use Modules\Core\Models\CategorieSolution;
use Modules\Pilotage\Http\Requests\Concerns\ValideChaineNonVide;

/**
 * API-L5 PATCH /pilotage/lignes-offre/{id}, schema EcritureLigneOffrePartielle
 * (EF-P2.1, EF-P2.4). Corps VIDE refuse (minProperties 1). Champs prohibited :
 * id, filiale_id, created_by, created_at. La desactivation passe par
 * actif = false, seul chemin de sortie (EF-P2.4) : aucune route DELETE.
 */
class EcritureLigneOffrePartielleRequest extends FormRequest
{
    use ValideChaineNonVide;
    use ValideExistenceDeTable;

    /** @var list<string> */
    private const CHAMPS_MODIFIABLES = ['libelle', 'description', 'ordre', 'actif', 'categories_solution_ids'];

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
                'sometimes', 'string', 'max:120',
                $this->regleNonVideApresTrim('Le libelle ne peut pas etre vide.'),
                $this->regleLibelleUniqueDansLaFiliale(),
            ],
            'description' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'ordre' => ['sometimes', 'integer', 'min:0', 'max:32767'],
            'actif' => ['sometimes', 'boolean'],
            'categories_solution_ids' => ['sometimes', 'array'],
            'categories_solution_ids.*' => [
                'integer', 'min:1', 'distinct',
                $this->regleExisteDansLePerimetre(CategorieSolution::class),
            ],

            'id' => ['prohibited'],
            'filiale_id' => ['prohibited'],
            'created_by' => ['prohibited'],
            'created_at' => ['prohibited'],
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

    private function regleLibelleUniqueDansLaFiliale(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            if (! is_string($value)) {
                return;
            }

            $ligne = $this->route('id');
            $filialeId = DB::table('pilotage.ligne_offre')->where('id', $ligne)->value('filiale_id');

            if ($filialeId === null) {
                return;
            }

            $existe = DB::table('pilotage.ligne_offre')
                ->where('filiale_id', $filialeId)
                ->where('id', '!=', $ligne)
                ->whereRaw('lower(btrim(libelle)) = lower(btrim(?))', [$value])
                ->exists();

            if ($existe) {
                $fail('Ce libelle est deja utilise dans cette filiale.');
            }
        };
    }
}
