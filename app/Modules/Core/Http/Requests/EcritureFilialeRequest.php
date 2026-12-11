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
 * telephone borne a 40 (BUG-L1-05, QA-L1 iteration 1) : la colonne
 * core_filiale.telephone a ete elargie de varchar(30) a varchar(40) par
 * database/migrations/core/2026_09_16_000031_elargir_longueurs_conformes_a_api_l1.php
 * pour rejoindre le maxLength du contrat OpenAPI gele — c'est desormais la
 * base qui suit le contrat, plus l'inverse.
 *
 * regleExiste()/regleUnique() (Modules\Core\Http\Requests\Concerns\ValideExistenceDeTable)
 * remplacent 'exists:core_groupe,id' / 'unique:core_filiale,code' :
 * PostgreSQL qualifie ses tables par schema (core_groupe), et le parseur de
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
            'groupe_id' => ['required', 'integer', 'min:1', $this->regleExiste('core_groupe')],
            'code' => ['required', 'string', 'min:2', 'max:10', $this->regleUnique('core_filiale', 'code')],
            'raison_sociale' => ['required', 'string', 'min:2', 'max:150'],
            'pays' => ['required', 'string', 'size:2'],
            // ADDENDUM (mission BI dirigeant_groupe, 14/10/2026, decision
            // utilisateur explicite, docs/decisions.md) — core_filiale.ville
            // varchar(100) NULL.
            'ville' => ['nullable', 'string', 'max:100'],
            'devise' => ['nullable', 'string', 'size:3'],
            'rccm' => ['nullable', 'string', 'max:50'],
            'compte_contribuable' => ['nullable', 'string', 'max:50'],
            'adresse' => ['nullable', 'string', 'max:255'],
            'telephone' => ['nullable', 'string', 'max:40'],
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
