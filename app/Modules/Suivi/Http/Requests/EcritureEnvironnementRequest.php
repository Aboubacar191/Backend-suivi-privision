<?php

namespace Modules\Suivi\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Modules\Core\Http\Requests\Concerns\ValideExistenceDeTable;
use Modules\Core\Models\CategorieSolution;

/**
 * API-L3 tag Environnement, POST /suivi/tiers/{id}/environnement, schema
 * EcritureEnvironnement — mission dev-backend du 07/10/2026 (bouton
 * « Ajouter une solution » de l'ecran 22).
 *
 * tiers_id et filiale_id NE SONT PAS ACCEPTES : le tiers du chemin est la
 * SEULE source (meme convention que Modules\Core\Http\Requests\
 * EcritureContactRequest), ce qui rend structurellement impossible de
 * rattacher une solution a un tiers d'une autre filiale.
 *
 * categorie_solution_id : MEME regle de cloisonnement que
 * categories_solution_ids.* sur Modules\Core\Http\Requests\
 * EcripturePisteRequest — regleExisteDansLePerimetre(CategorieSolution::class),
 * qui applique le Global Scope de filiale (perimetre de l'utilisateur
 * authentifie) et rend la MEME erreur 422 qu'un identifiant inexistant pour
 * une categorie d'une autre filiale (CA-41, pas d'oracle d'enumeration).
 * AUCUN filtre sur 'actif' : ni EcripturePisteRequest ni
 * Modules\Core\Services\ServicePiste ne filtrent la categorie sur ce champ
 * pour ce meme usage (FK simple) — etendre cette regle ici creerait une
 * divergence avec le code deja livre et reviendrait a inventer une RG non
 * documentee (CLAUDE.md « ne jamais ecrire une regle de calcul sans RG »).
 *
 * date_acquisition : date metier SANS HEURE (ISO 8601, 'Y-m-d'), comme
 * 'echeance' sur Modules\Suivi\Http\Requests\EcritureActionRequest. Aucune
 * contrainte de non-futur : aucune RG ne l'exige et le CDC ne l'interdit pas
 * (une acquisition recente peut etre saisie le jour meme ou en avance).
 */
class EcritureEnvironnementRequest extends FormRequest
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
            'categorie_solution_id' => ['required', 'integer', 'min:1', $this->regleExisteDansLePerimetre(CategorieSolution::class)],
            'detail' => ['nullable', 'string'],
            'date_acquisition' => ['nullable', 'date_format:Y-m-d'],
            'fournisseur' => ['nullable', 'string', 'max:150'],

            'tiers_id' => ['prohibited'],
            'filiale_id' => ['prohibited'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'categorie_solution_id.required' => 'La categorie de solution est obligatoire.',
            'categorie_solution_id.integer' => 'La categorie de solution est invalide.',
            'tiers_id.prohibited' => 'Le tiers est deduit du chemin, jamais saisi.',
            'date_acquisition.date_format' => "La date d'acquisition doit etre au format AAAA-MM-JJ.",
        ];
    }
}
