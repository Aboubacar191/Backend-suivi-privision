<?php

namespace Modules\Core\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;
use Modules\Core\Http\Requests\Concerns\ValideExistenceDeTable;
use Modules\Core\Models\Contact;
use Modules\Core\Models\Piste;

/**
 * API-L2 POST /devis, schema EcritureDevis — US-24, ADR-L2-05. statut,
 * version, parent_id, date_acceptation, pdf_path et filiale_id ne sont PAS
 * acceptes. Le GATE « totaux acceptes seulement si le module suivi est
 * INACTIF » n'est PAS verifie ici (il exige une lecture d'etat
 * d'installation, core.module_filiale) : porte par
 * Modules\Core\Services\ServiceDevis (422 totaux_calcules_par_le_module_suivi),
 * de la meme facon que RG-10 vit dans le service et non la FormRequest.
 */
class EcritureDevisRequest extends FormRequest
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
            'piste_id' => ['required', 'integer', 'min:1', $this->regleExisteDansLePerimetre(Piste::class)],
            'contact_destinataire_id' => ['nullable', 'integer', 'min:1', $this->regleExisteDansLePerimetre(Contact::class)],
            'date_validite' => ['nullable', 'date'],
            'duree_engagement_mois' => ['nullable', 'integer', 'min:0'],
            'devise' => ['sometimes', 'string', 'size:3'],
            'externe' => ['sometimes', 'boolean'],
            'numero' => ['nullable', 'string', 'max:30'],
            'total_ht' => ['nullable', 'integer', 'min:0'],
            'total_tva' => ['nullable', 'integer', 'min:0'],
            'total_ttc' => ['nullable', 'integer', 'min:0'],
            'total_recurrent_mensuel_ht' => ['nullable', 'integer', 'min:0'],
            'remise_globale' => ['nullable', 'numeric', 'min:0', 'max:100'],

            'statut' => ['prohibited'],
            'version' => ['prohibited'],
            'parent_id' => ['prohibited'],
            'date_acceptation' => ['prohibited'],
            'pdf_path' => ['prohibited'],
            'filiale_id' => ['prohibited'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            // API-L2 EcritureDevis.numero : « Accepte UNIQUEMENT si externe
            // vaut true. Sinon 422. »
            if ($this->filled('numero') && $this->boolean('externe') === false) {
                $validator->errors()->add('numero', 'Un numero ne peut etre saisi que pour un devis externe (externe=true).');
            }

            // API-L2 components.schemas.Devis.total_ttc : « Coherence
            // total_ttc >= total_ht verifiee par le service, pas par la
            // base » — verifiee ici en tant que regle de FORME pure (aucun
            // acces base au-dela des existences deja validees), le service
            // portant le GATE d'ecriture lui-meme (module suivi actif).
            $totalHt = $this->input('total_ht');
            $totalTtc = $this->input('total_ttc');

            if (is_numeric($totalHt) && is_numeric($totalTtc) && (int) $totalTtc < (int) $totalHt) {
                $validator->errors()->add('total_ttc', 'Le total TTC ne peut pas etre inferieur au total HT.');
            }
        });
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'piste_id.required' => 'La piste est obligatoire.',
        ];
    }
}
