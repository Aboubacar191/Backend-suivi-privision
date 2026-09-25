<?php

namespace Modules\Suivi\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;
use Modules\Core\Http\Requests\Concerns\ValideExistenceDeTable;
use Modules\Core\Models\CategorieSolution;
use Modules\Suivi\Http\Requests\Concerns\ReglesEcritureArticle;
use Modules\Suivi\Models\Article;

/**
 * API-L4 PATCH /suivi/articles/{id}, schema EcritureArticlePartielle —
 * modification PARTIELLE : seuls les champs presents sont ecrits.
 * minProperties:1 du contrat -> corps vide REFUSE (422 de forme, verifie
 * explicitement dans withValidator()).
 *
 * COHERENCE SUR L'ETAT RESULTANT, PAS SUR LE SEUL CORPS RECU (API-L4) :
 * prix_plancher <= prix_ht et recurrent = (periodicite IS NOT NULL) sont
 * evalues en combinant les champs presents dans le corps et l'etat ACTUEL
 * de l'article cible (articleCible()) — sinon la regle se contourne en
 * n'envoyant qu'un champ sur deux.
 *
 * filiale_id, created_by, updated_by, id : prohibited (memes raisons qu'a
 * la creation).
 */
class EcritureArticlePartielleRequest extends FormRequest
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
        $regles = $this->reglesArticle(partielle: true);

        $regles['categorie_solution_id'][] = $this->regleExisteDansLePerimetre(CategorieSolution::class);
        $regles['reference'][] = $this->regleReferenceUniqueDansLaFiliale($this->articleId());

        $regles['filiale_id'] = ['prohibited'];
        $regles['created_by'] = ['prohibited'];
        $regles['updated_by'] = ['prohibited'];
        $regles['id'] = ['prohibited'];

        return $regles;
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            if ($this->all() === []) {
                $validator->errors()->add('corps', 'Le corps ne peut pas etre vide : au moins un champ doit etre fourni.');

                return;
            }

            $article = $this->articleCible();

            $this->validerCoherencePrixResultant($validator, $article);
            $this->validerCoherencePeriodiciteResultante($validator, $article);
        });
    }

    /**
     * Extrait de withValidator() : coherence prix_plancher <= prix_ht sur
     * l'etat resultant (voir en-tete de classe). Isole pour rester sous les
     * seuils de complexite (ARCHI-L0), comportement inchange.
     */
    private function validerCoherencePrixResultant(Validator $validator, ?Article $article): void
    {
        $prixHt = $this->has('prix_ht') ? (int) $this->input('prix_ht') : $article?->prix_ht;
        $prixPlancher = $this->has('prix_plancher') ? $this->input('prix_plancher') : $article?->prix_plancher;

        if ($prixPlancher !== null && $prixHt !== null && (int) $prixPlancher > (int) $prixHt) {
            $validator->errors()->add('prix_plancher', 'Le prix plancher resultant ne peut pas depasser le prix HT resultant.');
        }
    }

    /**
     * Extrait de withValidator() : coherence recurrent/periodicite sur
     * l'etat resultant (voir en-tete de classe). Isole pour rester sous les
     * seuils de complexite (ARCHI-L0), comportement inchange.
     */
    private function validerCoherencePeriodiciteResultante(Validator $validator, ?Article $article): void
    {
        $recurrentExistant = $article !== null && $article->recurrent;
        $recurrent = $this->has('recurrent') ? $this->boolean('recurrent') : $recurrentExistant;
        $periodicite = $this->has('periodicite') ? $this->input('periodicite') : $article?->periodicite;

        if ($recurrent && $periodicite === null) {
            $validator->errors()->add('periodicite', 'Un article recurrent doit avoir une periodicite (etat resultant).');
        }

        if (! $recurrent && $periodicite !== null) {
            $validator->errors()->add('periodicite', 'Un article ponctuel ne peut pas avoir de periodicite (etat resultant).');
        }
    }

    private function articleId(): ?int
    {
        $id = $this->route('id');

        return $id === null ? null : (int) $id;
    }

    /**
     * Deja soumis au Global Scope de filiale (nature Commerciale) : un
     * article hors perimetre rend null ici, exactement comme un article
     * inexistant — le controleur rendra 404 via findOrFail(), jamais un
     * oracle d'appartenance inter-filiale.
     */
    private function articleCible(): ?Article
    {
        $id = $this->articleId();

        return $id === null ? null : Article::query()->find($id);
    }
}
