<?php

namespace Modules\Core\Http\Controllers\Concerns;

use Illuminate\Database\QueryException;
use Modules\Core\Exceptions\ConflitDonnees;

/**
 * ARCHI-L1 § standards.enveloppe_erreur (409) — traduit une contrainte
 * UNIQUE de PostgreSQL (SQLSTATE 23505) en reponse metier { message, code }
 * au lieu d'un 500. Ce n'est pas une regle de gestion : la regle elle-meme
 * (unicite) est portee par la base (CLAUDE.md § « Donnees ») ; cette
 * traduction ne fait que choisir le bon code HTTP pour une contrainte deja
 * decidee ailleurs. Toute AUTRE QueryException continue de remonter telle
 * quelle (500), ce qui reste correct : seule une violation d'unicite est un
 * conflit metier attendu.
 */
trait TraduitConflitsBaseDeDonnees
{
    /**
     * @template TResultat
     *
     * @param  callable(): TResultat  $operation
     * @return TResultat
     */
    protected function traduireConflitUnicite(callable $operation, string $codeMetier, string $message): mixed
    {
        try {
            return $operation();
        } catch (QueryException $exception) {
            if ($this->estUneViolationUnicite($exception)) {
                throw new ConflitDonnees($codeMetier, $message);
            }

            throw $exception;
        }
    }

    private function estUneViolationUnicite(QueryException $exception): bool
    {
        return ($exception->errorInfo[0] ?? null) === '23505';
    }
}
