<?php

namespace Modules\Core\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * API-L2 POST /tiers/{id}/archiver, schema ArchivageTiers — RG-22. Seule
 * sortie du referentiel actif ; le motif est obligatoire (un archivage sans
 * motif serait une suppression deguisee et non tracee).
 */
class ArchivageTiersRequest extends FormRequest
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
            'motif' => ['required', 'string', 'min:3', 'max:255'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'motif.required' => "Le motif d'archivage est obligatoire.",
        ];
    }
}
