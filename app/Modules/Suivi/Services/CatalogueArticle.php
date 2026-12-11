<?php

namespace Modules\Suivi\Services;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Modules\Core\Exceptions\ConflitDonnees;
use Modules\Core\Models\Utilisateur;
use Modules\Suivi\Models\Article;

/**
 * ARCHI-L4 § conventions.services_imposes — Suivi\Services\CatalogueArticle.
 * docs/api.md ligne 99 : GET/POST/PATCH /suivi/articles,
 * POST /suivi/articles/import. Creation, modification partielle, import en
 * lot et retrait (actif = false, via modifier()) du catalogue de la
 * filiale (EF-11.x, RG-30, RG-22).
 *
 * filiale_id est DERIVE DU CONTEXTE par
 * Modules\Core\Models\Concerns\AppartientAFiliale (creating()) : cette
 * classe ne le fixe jamais elle-meme.
 *
 * ARB-L4-03 — PRODUCTEUR PRESCRIT du 409 'article_reference_existante' :
 * chaque methode d'ecriture attrape la QueryException SQLSTATE 23505
 * portant la contrainte d'unicite (filiale_id, reference) — nommee
 * uq_article_filiale_reference dans la migration livree
 * (database/migrations/suivi/2026_09_18_000280_create_suivi_article_table.php,
 * ligne 65 — le contrat API-L4 nomme 'uq_article_reference_filiale', ecart
 * de NOM signale au rapport de livraison, la migration deja appliquee fait
 * foi, CLAUDE.md regle 5). Meme patron que
 * Modules\Suivi\Services\AffectationCompte::creerUneLigne (L3, lignes
 * 142-151). SANS CE catch, le 409 serait une branche morte et l'operation
 * rendrait 500 en concurrence.
 */
class CatalogueArticle
{
    private const CONTRAINTE_REFERENCE_UNIQUE = 'uq_article_filiale_reference';

    /**
     * @param  array<string, mixed>  $donnees
     */
    public function creer(array $donnees, Utilisateur $auteur): Article
    {
        try {
            $article = Article::query()->create([
                ...$donnees,
                'created_by' => $auteur->getKey(),
                'updated_by' => $auteur->getKey(),
            ]);
        } catch (QueryException $exception) {
            throw $this->traduireOuRelancer($exception, (string) ($donnees['reference'] ?? ''));
        }

        // create() ne rafraichit PAS les colonnes remplies par un DEFAUT de
        // colonne (recurrent, actif) quand elles sont absentes de $donnees :
        // seule la cle primaire est relue apres l'INSERT. refresh() relit
        // l'etat REEL depuis la base, exactement comme modifier() le fait
        // deja apres UPDATE.
        return $article->refresh();
    }

    /**
     * @param  array<string, mixed>  $donnees
     */
    public function modifier(Article $article, array $donnees, Utilisateur $auteur): Article
    {
        $article->fill($donnees);
        $article->updated_by = $auteur->getKey();

        try {
            $article->save();
        } catch (QueryException $exception) {
            throw $this->traduireOuRelancer($exception, (string) ($donnees['reference'] ?? $article->reference));
        }

        return $article->refresh();
    }

    /**
     * ARB-L4-04 — transaction ATOMIQUE tout ou rien : toute exception levee
     * ici (y compris ConflitDonnees traduite d'une collision concurrente)
     * annule l'import ENTIER, y compris les articles qui precedaient la
     * ligne fautive.
     *
     * @param  list<array<string, mixed>>  $articles
     * @return array{crees: int, mis_a_jour: int, data: list<Article>}
     */
    public function importer(array $articles, string $mode, Utilisateur $auteur): array
    {
        return DB::transaction(function () use ($articles, $mode, $auteur): array {
            $crees = 0;
            $misAJour = 0;
            $resultats = [];

            foreach ($articles as $donnees) {
                [$article, $futCree] = $this->importerUnElement($donnees, $mode, $auteur);

                $resultats[] = $article;

                if ($futCree) {
                    $crees++;
                } else {
                    $misAJour++;
                }
            }

            return ['crees' => $crees, 'mis_a_jour' => $misAJour, 'data' => $resultats];
        });
    }

    /**
     * RG-30 vaut aussi a l'import : une mise a jour ne touche AUCUN devis
     * existant, aucun chemin de lecture ne repassant par l'article.
     *
     * @param  array<string, mixed>  $donnees
     * @return array{0: Article, 1: bool}
     */
    private function importerUnElement(array $donnees, string $mode, Utilisateur $auteur): array
    {
        $existant = $mode === 'creation_et_mise_a_jour'
            ? Article::query()->where('reference', $donnees['reference'] ?? null)->first()
            : null;

        if ($existant === null) {
            return [$this->creer($donnees, $auteur), true];
        }

        $existant->fill($donnees);
        $existant->updated_by = $auteur->getKey();

        try {
            $existant->save();
        } catch (QueryException $exception) {
            throw $this->traduireOuRelancer($exception, (string) ($donnees['reference'] ?? $existant->reference));
        }

        return [$existant, false];
    }

    private function traduireOuRelancer(QueryException $exception, string $reference): \Throwable
    {
        if ($this->estViolationReferenceUnique($exception)) {
            return new ConflitDonnees(
                'article_reference_existante',
                "La reference '{$reference}' existe deja dans cette filiale."
            );
        }

        return $exception;
    }

    private function estViolationReferenceUnique(QueryException $exception): bool
    {
        return in_array((string) ($exception->errorInfo[0] ?? $exception->getCode()), ['23505', '23000'], true)
            && str_contains($exception->getMessage(), self::CONTRAINTE_REFERENCE_UNIQUE);
    }
}
