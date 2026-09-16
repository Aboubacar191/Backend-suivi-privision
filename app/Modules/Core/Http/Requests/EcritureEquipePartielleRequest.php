<?php

namespace Modules\Core\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Validator;
use Modules\Core\Http\Requests\Concerns\ValideExistenceDeTable;
use Modules\Core\Models\Equipe;

/**
 * API-L1 PATCH /equipes/{id}, schema EcritureEquipePartielle — EF-1.2.
 * Aucun 409 n'est declare pour cette route (401/403/404/422 seulement) :
 * l'unicite (filiale_id, lower(libelle)) est donc verifiee ici, en 422,
 * comme pour la creation.
 */
class EcritureEquipePartielleRequest extends FormRequest
{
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
            'libelle' => ['sometimes', 'string', 'min:2', 'max:120'],
            'responsable_id' => ['sometimes', 'nullable', 'integer', 'min:1', $this->regleExiste('core.utilisateur')],
            'actif' => ['sometimes', 'boolean'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            if ($this->all() === []) {
                $validator->errors()->add('_', 'Au moins un champ doit etre fourni.');
            }

            if (! $this->filled('libelle')) {
                return;
            }

            $equipe = Equipe::query()->find($this->route('id'));

            if ($equipe === null) {
                return;
            }

            $libelle = $this->string('libelle')->toString();

            if (DB::table('core.equipe')
                ->where('filiale_id', $equipe->filiale_id)
                ->where('id', '!=', $equipe->getKey())
                ->whereRaw('lower(libelle) = ?', [mb_strtolower($libelle)])
                ->exists()) {
                $validator->errors()->add('libelle', 'Ce libelle est deja utilise dans cette filiale.');
            }
        });
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [];
    }
}
