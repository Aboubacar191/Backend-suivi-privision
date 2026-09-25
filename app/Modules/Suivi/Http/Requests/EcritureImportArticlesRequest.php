<?php

namespace Modules\Suivi\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;
use Modules\Core\Http\Requests\Concerns\ValideExistenceDeTable;
use Modules\Core\Models\CategorieSolution;
use Modules\Suivi\Http\Requests\Concerns\ReglesEcritureArticle;
use Modules\Suivi\Models\Article;

/**
 * API-L4 POST /suivi/articles/import, schema EcritureImportArticles —
 * ARB-L4-04 : corps JSON, transaction ATOMIQUE tout ou rien, mode EXPLICITE
 * dont le defaut est le moins destructeur ('creation_seule'). BORNE DE 500
 * ARTICLES PAR APPEL (regle de charge, 422 de forme, sans code).
 *
 * Chaque element de 'articles' porte les MEMES regles qu'EcritureArticle
 * (ReglesEcritureArticle::reglesArticle(), non partielle : tous les champs
 * requis a la creation le restent ici). Les cles de errors DESIGNENT LA
 * LIGNE par son index : 'articles.12.prix_ht' (API-L4).
 *
 * DEUX VERIFICATIONS SUPPLEMENTAIRES, propres au LOT et non a un article
 * isole, portees par withValidator() : (a) une reference EN DOUBLE A
 * L'INTERIEUR DU LOT, quel que soit le mode ; (b) en mode 'creation_seule',
 * une reference DEJA PRESENTE DANS LA FILIALE — HORS CONCURRENCE, cas
 * NOMINAL, 422 de forme (le 409 'article_reference_existante' ne couvre que
 * la collision concurrente, ARB-L4-03).
 */
class EcritureImportArticlesRequest extends FormRequest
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
        $regles = [
            'mode' => ['sometimes', 'string', 'in:creation_seule,creation_et_mise_a_jour'],
            'articles' => ['required', 'array', 'min:1', 'max:500'],
        ];

        foreach ($this->reglesArticle(partielle: false) as $champ => $regleChamp) {
            $regles["articles.*.{$champ}"] = $regleChamp;
        }

        $regles['articles.*.categorie_solution_id'][] = $this->regleExisteDansLePerimetre(CategorieSolution::class);

        foreach (['filiale_id', 'created_by', 'updated_by', 'id'] as $champInterdit) {
            $regles["articles.*.{$champInterdit}"] = ['prohibited'];
        }

        return $regles;
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            /** @var list<array<string, mixed>> $articles */
            $articles = (array) $this->input('articles', []);
            $mode = (string) $this->input('mode', 'creation_seule');

            $referencesVues = [];

            foreach ($articles as $index => $article) {
                $this->verifierElementDuLot($validator, $article, $index, $mode, $referencesVues);
            }
        });
    }

    /**
     * @param  array<string, mixed>  $article
     * @param  array<string, bool>  $referencesVues
     */
    private function verifierElementDuLot(Validator $validator, array $article, int|string $index, string $mode, array &$referencesVues): void
    {
        $this->verifierReferenceDuLot($validator, $article, $index, $mode, $referencesVues);
        $this->verifierPeriodiciteDuLot($validator, $article, $index);
        $this->verifierPrixDuLot($validator, $article, $index);
    }

    /**
     * Extrait de verifierElementDuLot() : double a l'interieur du lot et,
     * en mode creation_seule, collision hors concurrence avec la filiale.
     * Isole pour rester sous les seuils de complexite (ARCHI-L0),
     * comportement inchange.
     *
     * @param  array<string, mixed>  $article
     * @param  array<string, bool>  $referencesVues
     */
    private function verifierReferenceDuLot(Validator $validator, array $article, int|string $index, string $mode, array &$referencesVues): void
    {
        $reference = $article['reference'] ?? null;

        if (! is_string($reference)) {
            return;
        }

        if (isset($referencesVues[$reference])) {
            $validator->errors()->add("articles.{$index}.reference", "La reference '{$reference}' est en double dans le lot soumis.");
        }

        $referencesVues[$reference] = true;

        if ($mode === 'creation_seule' && Article::query()->where('reference', $reference)->exists()) {
            $validator->errors()->add("articles.{$index}.reference", "La reference '{$reference}' existe deja dans cette filiale.");
        }
    }

    /**
     * Extrait de verifierElementDuLot() : coherence recurrent/periodicite
     * de l'element du lot. Isole pour rester sous les seuils de complexite
     * (ARCHI-L0), comportement inchange.
     *
     * @param  array<string, mixed>  $article
     */
    private function verifierPeriodiciteDuLot(Validator $validator, array $article, int|string $index): void
    {
        $recurrent = (bool) ($article['recurrent'] ?? false);
        $periodicite = $article['periodicite'] ?? null;

        if ($recurrent && $periodicite === null) {
            $validator->errors()->add("articles.{$index}.periodicite", 'Un article recurrent doit avoir une periodicite.');
        }

        if (! $recurrent && $periodicite !== null) {
            $validator->errors()->add("articles.{$index}.periodicite", 'Un article ponctuel ne peut pas avoir de periodicite.');
        }
    }

    /**
     * Extrait de verifierElementDuLot() : coherence prix_plancher <=
     * prix_ht de l'element du lot. Isole pour rester sous les seuils de
     * complexite (ARCHI-L0), comportement inchange.
     *
     * @param  array<string, mixed>  $article
     */
    private function verifierPrixDuLot(Validator $validator, array $article, int|string $index): void
    {
        $prixHt = $article['prix_ht'] ?? null;
        $prixPlancher = $article['prix_plancher'] ?? null;

        if ($prixPlancher !== null && $prixHt !== null && (int) $prixPlancher > (int) $prixHt) {
            $validator->errors()->add("articles.{$index}.prix_plancher", 'Le prix plancher ne peut pas depasser le prix HT.');
        }
    }
}
