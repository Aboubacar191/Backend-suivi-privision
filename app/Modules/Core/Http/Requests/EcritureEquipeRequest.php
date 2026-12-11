<?php

namespace Modules\Core\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Validator;
use Modules\Core\Http\Requests\Concerns\ValideExistenceDeTable;

/**
 * API-L1 POST /equipes, schema EcritureEquipe — EF-1.2, US-12. Aucun 409
 * n'est declare pour cette route (API-L1 « creerEquipe » : 401/403/422
 * seulement) : l'unicite (filiale_id, lower(libelle)) portee en base
 * (uq_equipe_filiale_libelle) est donc verifiee ICI et rendue en 422, pas
 * traduite en 409 par le controleur comme pour les cinq referentiels.
 */
class EcritureEquipeRequest extends FormRequest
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
            'filiale_id' => ['required', 'integer', 'min:1', $this->regleExiste('core_filiale')],
            'libelle' => ['required', 'string', 'min:2', 'max:120'],
            'responsable_id' => ['nullable', 'integer', 'min:1', $this->regleExiste('core_utilisateur')],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $filialeId = $this->integer('filiale_id');
            $libelle = $this->string('libelle')->toString();

            if ($filialeId > 0 && $libelle !== '' && DB::table('core_equipe')
                ->where('filiale_id', $filialeId)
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
        return [
            'filiale_id.required' => 'La filiale est obligatoire.',
            'libelle.required' => 'Le libelle est obligatoire.',
        ];
    }
}
