<?php

namespace Modules\Core\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Modules\Core\Http\Requests\Concerns\ValideExistenceDeTable;
use Modules\Core\Models\MotifPerte;

/**
 * API-L2 POST /pistes/{id}/statut, schema ChangementStatutPiste — RG-13,
 * RG-16. L'enum EXCLUT deliberement offre_emise (atteint uniquement par
 * l'emission d'un devis, RG-13) et qualification (etat initial, on n'y
 * revient jamais) : une valeur hors de cet enum echoue ici, en 422
 * generique de forme — le refus METIER specifique d'une transition
 * INTERDITE mais bien formee (ex. qualification -> gagnee) reste, lui,
 * rendu par Modules\Core\Services\TransitionStatutPiste (409
 * transition_statut_interdite), non reecrit.
 *
 * motif_id n'est PAS marque 'required_if' ici : Modules\Core\Services\
 * TransitionStatutPiste::transiter() porte deja cette regle (RG-16,
 * code motif_requis, 422) — la dupliquer ici produirait une erreur 422 SANS
 * ce code, un affaiblissement du contrat plutot qu'un renfort.
 */
class ChangementStatutPisteRequest extends FormRequest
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
            'statut' => ['required', 'string', 'in:en_cours,negociation,veille,gagnee,perdue,abandonnee'],
            'motif_id' => ['nullable', 'integer', 'min:1', $this->regleExisteDansLePerimetre(MotifPerte::class)],
            'commentaire' => ['nullable', 'string', 'max:2000'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'statut.required' => 'Le nouveau statut est obligatoire.',
            'statut.in' => 'Statut invalide pour ce chemin.',
        ];
    }
}
