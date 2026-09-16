<?php

namespace Modules\Core\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Modules\Core\Http\Requests\Concerns\ValideExistenceDeTable;

/**
 * API-L1 POST /filiales, schema EcritureFiliale — EF-1.1, US-12.
 * L'autorisation (admin_groupe uniquement) est verifiee par le controleur
 * via FilialePolicy, pas ici (Zero Trust : cette classe ne valide QUE la
 * forme du corps).
 *
 * Longueur de telephone bornee a 30 et non 40 comme l'annonce le schema
 * OpenAPI : la colonne core.filiale.telephone est un varchar(30)
 * (database/migrations/core/..._create_core_filiale_table.php). Ecart a
 * signaler au tech-lead (contrat non rouvert) — la contrainte la PLUS
 * stricte des deux est retenue pour ne jamais produire une erreur SQL de
 * troncature a la place d'un 422 propre.
 *
 * regleExiste()/regleUnique() (Modules\Core\Http\Requests\Concerns\ValideExistenceDeTable)
 * remplacent 'exists:core.groupe,id' / 'unique:core.filiale,code' :
 * PostgreSQL qualifie ses tables par schema (core.groupe), et le parseur de
 * la syntaxe CHAINE de Laravel (dont Rule::exists()/Rule::unique() ne sont
 * que des generateurs, via Stringable::__toString()) interprete tout
 * segment avant le DERNIER point comme un nom de CONNEXION, pas de schema —
 * CONSTATE a l'execution : « Database connection [core] not configured. ».
 */
class EcritureFilialeRequest extends FormRequest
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
            'groupe_id' => ['required', 'integer', 'min:1', $this->regleExiste('core.groupe')],
            'code' => ['required', 'string', 'min:2', 'max:10', $this->regleUnique('core.filiale', 'code')],
            'raison_sociale' => ['required', 'string', 'min:2', 'max:150'],
            'pays' => ['required', 'string', 'size:2'],
            'devise' => ['nullable', 'string', 'size:3'],
            'rccm' => ['nullable', 'string', 'max:50'],
            'compte_contribuable' => ['nullable', 'string', 'max:50'],
            'adresse' => ['nullable', 'string', 'max:255'],
            'telephone' => ['nullable', 'string', 'max:30'],
            'email' => ['nullable', 'string', 'email', 'max:180'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'groupe_id.required' => 'Le groupe est obligatoire.',
            'code.required' => 'Le code est obligatoire.',
            'raison_sociale.required' => 'La raison sociale est obligatoire.',
            'pays.size' => 'Le pays doit etre un code ISO a 2 lettres.',
            'devise.size' => 'La devise doit etre un code ISO a 3 lettres.',
        ];
    }
}
