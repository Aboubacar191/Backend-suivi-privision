<?php

namespace Modules\Suivi\Http\Requests\Concerns;

use Closure;
use Modules\Suivi\Models\Article;

/**
 * API-L4 components.schemas.EcritureArticle / EcritureArticlePartielle —
 * regles COMMUNES a la creation (POST /suivi/articles), la modification
 * partielle (PATCH /suivi/articles/{id}) et chaque element du lot d'import
 * (POST /suivi/articles/import, ARB-L4-04). Longueurs et bornes RECOPIEES
 * d'ARCHI-L4 modele_donnees, aucune inventee (BUG-L1-05, ARB-L1-01).
 *
 * categorie_solution_id EST REQUIS ICI (jamais nullable), alors qu'API-L4 le
 * type ["integer","null"] : la migration livree
 * (database/migrations/suivi/2026_09_18_000280_create_suivi_article_table.php,
 * ligne 31) pose la colonne SANS ->nullable(), donc NOT NULL en base. Une
 * migration appliquee ne se modifie pas (CLAUDE.md regle 5) ; accepter null
 * ici produirait une violation de contrainte NOT NULL a l'ecriture, c'est-a-
 * dire un 500 — jamais une reponse admissible. ECART SIGNALE AU RAPPORT DE
 * LIVRAISON.
 */
trait ReglesEcritureArticle
{
    /**
     * @return array<string, array<int, mixed>>
     */
    protected function reglesArticle(bool $partielle): array
    {
        $presence = $partielle ? 'sometimes' : 'required';

        return [
            'reference' => [$presence, 'string', 'min:1', 'max:40'],
            'designation' => [$presence, 'string', 'min:1', 'max:180'],
            'description' => ['nullable', 'string'],
            'type' => [$presence, 'string', 'in:materiel,licence,service,abonnement'],
            'unite' => [$presence, 'string', 'min:1', 'max:20'],
            'categorie_solution_id' => [$presence, 'integer', 'min:1'],
            'prix_ht' => [$presence, 'integer', 'min:0'],
            'taux_tva' => [$presence, $this->regleTauxValide()],
            'prix_plancher' => ['nullable', 'integer', 'min:0'],
            'remise_max' => ['nullable', $this->regleTauxValide()],
            'recurrent' => ['sometimes', 'boolean'],
            'periodicite' => ['nullable', 'string', 'in:mensuel,annuel'],
            'duree_engagement_defaut' => ['nullable', 'integer', 'min:1', 'max:32767'],
            'actif' => ['sometimes', 'boolean'],
        ];
    }

    /**
     * ADR-L4-01 — taux_tva et remise_max : CHAINE decimale a au plus deux
     * decimales, comprise entre 0 et 100 (decimal(5,2) en base). Les bornes
     * sont verifiees en ENTIER (centiemes de pour-cent), jamais en
     * flottant : cette FormRequest ne persiste rien et le seuil
     * occurrences_de_flottant_sur_un_montant ne porte que sur
     * app/Modules/Suivi/Services/, mais la discipline vaut ici par
     * coherence avec le reste du module (CLAUDE.md regle 6).
     */
    protected function regleTauxValide(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            if (! is_string($value) || preg_match('/^[0-9]{1,3}(\.[0-9]{1,2})?$/', $value) !== 1) {
                $fail('Le taux doit etre une chaine decimale a au plus deux decimales.');

                return;
            }

            if ($this->centiemes($value) > 10000) {
                $fail('Le taux doit etre compris entre 0 et 100.');
            }
        };
    }

    private function centiemes(string $valeur): int
    {
        [$entier, $decimales] = array_pad(explode('.', $valeur, 2), 2, '0');
        $decimales = str_pad($decimales, 2, '0');

        return ((int) $entier) * 100 + (int) $decimales;
    }

    /**
     * API-L4 POST /suivi/articles 422 — refus NOMINAL de l'unicite
     * (filiale_id, reference). Le 409 'article_reference_existante' ne
     * couvre QUE la collision CONCURRENTE (ARB-L4-03,
     * Modules\Suivi\Services\CatalogueArticle) : deux chemins distincts a
     * dessein. Article::query() est deja cloisonne par le Global Scope de
     * filiale (nature Commerciale) : la recherche porte donc sur la
     * filiale du contexte sans avoir a la nommer ici.
     */
    protected function regleReferenceUniqueDansLaFiliale(?int $ignorerId = null): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($ignorerId): void {
            if (! is_string($value)) {
                return;
            }

            $requete = Article::query()->where('reference', $value);

            if ($ignorerId !== null) {
                $requete->whereKeyNot($ignorerId);
            }

            if ($requete->exists()) {
                $fail("La reference '{$value}' est deja utilisee dans cette filiale.");
            }
        };
    }
}
