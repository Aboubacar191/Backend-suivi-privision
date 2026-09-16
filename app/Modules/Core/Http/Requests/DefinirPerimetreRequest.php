<?php

namespace Modules\Core\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Modules\Core\Http\Requests\Concerns\ValideExistenceDeTable;

/**
 * API-L1 PUT /utilisateurs/{id}/perimetre, schema EcritureDefinirPerimetre
 * — EF-1.4, RG-06, US-13, CA-15. « Tableau vide admis » (le dirigeant ne
 * voit alors plus rien) : la regle Laravel 'required' echouerait sur un
 * tableau vide, 'present' est utilisee a la place.
 *
 * regleExiste() (Modules\Core\Http\Requests\Concerns\ValideExistenceDeTable) :
 * evite Rule::exists('core.filiale', 'id'), qui echoue sur une table
 * qualifiee par schema PostgreSQL (cf. le commentaire de cette classe).
 */
class DefinirPerimetreRequest extends FormRequest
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
            'filiales' => ['present', 'array'],
            'filiales.*' => ['integer', 'min:1', 'distinct', $this->regleExiste('core.filiale')],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'filiales.present' => 'La liste des filiales est obligatoire (un tableau vide est admis).',
            'filiales.*.distinct' => 'Une filiale ne peut apparaitre plus dune fois.',
        ];
    }
}
