<?php

namespace Modules\Core\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Audit du 2026-12-07 (audit admin_groupe) — PATCH /groupe. L'ecran
 * « Parametres > Groupe » (frontend) proposait aussi 'pays' et
 * 'secteur_activite' : AUCUNE colonne correspondante sur core_groupe
 * (docs/schema-donnees.md : raison_sociale, devise_consolidation, logo_path,
 * actif uniquement) — ces deux champs ne sont PAS repris ici (CLAUDE.md
 * « jamais inventer une colonne absente du schema »).
 *
 * L'autorisation (admin_groupe uniquement, GroupePolicy::update) est
 * verifiee par le controleur, pas ici (Zero Trust : cette classe ne valide
 * QUE la forme du corps).
 */
class EcritureGroupePartielleRequest extends FormRequest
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
            'raison_sociale' => ['sometimes', 'string', 'min:2', 'max:150'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'raison_sociale.min' => 'La raison sociale doit comporter au moins 2 caracteres.',
            'raison_sociale.max' => 'La raison sociale ne peut pas depasser 150 caracteres.',
        ];
    }
}
