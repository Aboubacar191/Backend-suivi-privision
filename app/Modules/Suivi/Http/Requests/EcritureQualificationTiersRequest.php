<?php

namespace Modules\Suivi\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/**
 * Decision LLM Council D3 (16/11/2026) — validation de la qualification
 * financiere et actionnariale d'un tiers (zero flottant, CLAUDE.md regle 6).
 */
class EcritureQualificationTiersRequest extends FormRequest
{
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
            'groupe_appartenance' => ['nullable', 'string', 'max:150'],
            'forme_juridique' => ['nullable', 'string', 'max:80'],
            'capital_social' => ['nullable', 'integer', 'min:0'],
            'part_actionnariat_prive' => ['nullable', 'numeric', 'min:0', 'max:100', 'regex:/^\d{1,3}(\.\d{1,2})?$/'],
            'part_actionnariat_public' => ['nullable', 'numeric', 'min:0', 'max:100', 'regex:/^\d{1,3}(\.\d{1,2})?$/'],
            'nombre_filiales' => ['nullable', 'integer', 'min:0'],
            'nombre_agences' => ['nullable', 'integer', 'min:0'],
            'date_creation_entreprise' => ['nullable', 'date_format:Y-m-d'],
        ];
    }

    /**
     * @return list<callable>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                $prive = $this->input('part_actionnariat_prive');
                $public = $this->input('part_actionnariat_public');

                if (is_numeric($prive) && is_numeric($public)) {
                    $centiemes = $this->enCentiemes((string) $prive) + $this->enCentiemes((string) $public);
                    if ($centiemes > 10_000) {
                        $validator->errors()->add(
                            'part_actionnariat_public',
                            'La somme des parts d\'actionnariat prive et public ne peut pas depasser 100 %.'
                        );
                    }
                }
            },
        ];
    }

    private function enCentiemes(string $valeur): int
    {
        $morceaux = explode('.', $valeur, 2);
        $entier = (int) $morceaux[0];
        $decimales = isset($morceaux[1]) ? (int) str_pad(substr($morceaux[1], 0, 2), 2, '0') : 0;

        return $entier * 100 + $decimales;
    }
}
