<?php

namespace Modules\Suivi\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;
use Modules\Core\Http\Requests\Concerns\ValideExistenceDeTable;
use Modules\Core\Models\CategorieSolution;
use Modules\Suivi\Http\Requests\Concerns\ReglesEcritureArticle;

/**
 * API-L4 POST /suivi/articles, schema EcritureArticle — EF-11.x, RG-30.
 * Longueurs et bornes RECOPIEES d'ARCHI-L4 modele_donnees (BUG-L1-05,
 * ARB-L1-01).
 *
 * filiale_id, created_by, updated_by, id NE SONT PAS ACCEPTES (prohibited) :
 * filiale_id est DERIVE DU CONTEXTE par
 * Modules\Core\Models\Concerns\AppartientAFiliale (creating()), jamais
 * accepte en entree — un responsable ne pose pas un article dans une
 * filiale voisine.
 *
 * UNICITE DE LA REFERENCE — DEUX CHEMINS DISTINCTS A DESSEIN (API-L4) : le
 * cas NOMINAL est le 422 de forme rendu par regleReferenceUniqueDansLaFiliale()
 * ci-dessous ; le cas CONCURRENT est le 409 'article_reference_existante',
 * producteur Modules\Suivi\Services\CatalogueArticle::creer (ARB-L4-03).
 */
class EcritureArticleRequest extends FormRequest
{
    use ReglesEcritureArticle;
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
        $regles = $this->reglesArticle(partielle: false);

        $regles['categorie_solution_id'][] = $this->regleExisteDansLePerimetre(CategorieSolution::class);
        $regles['reference'][] = $this->regleReferenceUniqueDansLaFiliale();

        $regles['filiale_id'] = ['prohibited'];
        $regles['created_by'] = ['prohibited'];
        $regles['updated_by'] = ['prohibited'];
        $regles['id'] = ['prohibited'];

        return $regles;
    }

    /**
     * RG-30 : coherence recurrent/periodicite et prix_plancher <= prix_ht,
     * evaluee A LA CREATION sur le corps recu (les deux champs, quand ils
     * comptent, sont toujours presents ensemble ici — 'prix_ht' est
     * required).
     */
    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $prixHt = $this->input('prix_ht');
            $prixPlancher = $this->input('prix_plancher');

            if ($prixPlancher !== null && $prixHt !== null && (int) $prixPlancher > (int) $prixHt) {
                $validator->errors()->add('prix_plancher', 'Le prix plancher ne peut pas depasser le prix HT.');
            }

            $recurrent = $this->boolean('recurrent');
            $periodicite = $this->input('periodicite');

            if ($recurrent && $periodicite === null) {
                $validator->errors()->add('periodicite', 'Un article recurrent doit avoir une periodicite.');
            }

            if (! $recurrent && $periodicite !== null) {
                $validator->errors()->add('periodicite', 'Un article ponctuel ne peut pas avoir de periodicite.');
            }
        });
    }
}
