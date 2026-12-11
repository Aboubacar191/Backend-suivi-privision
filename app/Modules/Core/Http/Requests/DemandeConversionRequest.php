<?php

namespace Modules\Core\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Modules\Core\Http\Requests\Concerns\ValideExistenceDeTable;
use Modules\Core\Models\Devis;
use Modules\Core\Models\Piste;

/**
 * API-L2 POST /tiers/{id}/convertir, schema DemandeConversion — RG-25,
 * US-25, CA-36, ADR-L2-04. LES CINQ CHAMPS SONT REQUIS SANS EXCEPTION :
 * aucun defaut, aucune tolerance. L'appartenance de contact_facturation_id
 * AU TIERS DU CHEMIN est reverifiee par Modules\Core\Services\ConversionTiers
 * (fenetre TOCTOU, 422 contact_hors_tiers) : cette FormRequest ne verifie
 * que l'EXISTENCE du contact, pas son proprietaire.
 */
class DemandeConversionRequest extends FormRequest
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
            'rccm' => ['required', 'string', 'min:1', 'max:50'],
            'compte_contribuable' => ['required', 'string', 'min:1', 'max:50'],
            'adresse_facturation' => ['required', 'string', 'min:1', 'max:255'],
            'contact_facturation_id' => ['required', 'integer', 'min:1', $this->regleExiste('core_contact')],
            'conditions_paiement' => ['required', 'string', 'min:1', 'max:255'],
            'piste_id' => ['nullable', 'integer', 'min:1', $this->regleExisteDansLePerimetre(Piste::class)],
            'devis_id' => ['nullable', 'integer', 'min:1', $this->regleExisteDansLePerimetre(Devis::class)],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'rccm.required' => 'Le RCCM est obligatoire pour convertir un prospect en client (RG-25).',
            'compte_contribuable.required' => 'Le compte contribuable est obligatoire pour convertir (RG-25).',
            'adresse_facturation.required' => "L'adresse de facturation est obligatoire pour convertir (RG-25).",
            'contact_facturation_id.required' => 'Le contact de facturation est obligatoire pour convertir (RG-25).',
            'conditions_paiement.required' => 'Les conditions de paiement sont obligatoires pour convertir (RG-25).',
        ];
    }
}
