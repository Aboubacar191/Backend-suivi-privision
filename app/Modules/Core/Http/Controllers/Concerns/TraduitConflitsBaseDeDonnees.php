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
     * @param  array<string, array{string, string}>  $correspondancesSupplementaires  Demande
     *                                                                                directe (hors maquette) : FonctionDecisionnelle porte DEUX
     *                                                                                contraintes uniques (libelle, puis code depuis la migration
     *                                                                                2026_10_09_000055) alors que les quatre autres referentiels n'en
     *                                                                                portent qu'une. Associe un FRAGMENT du nom de la contrainte
     *                                                                                PostgreSQL (tel qu'il apparait dans le message d'erreur) a son
     *                                                                                propre [codeMetier, message] ; $codeMetier/$message restent le
     *                                                                                COMPORTEMENT PAR DEFAUT, inchange pour les quatre referentiels qui
     *                                                                                ne fournissent pas ce tableau.
     * @return TResultat
     */
    protected function traduireConflitUnicite(
        callable $operation,
        string $codeMetier,
        string $message,
        array $correspondancesSupplementaires = [],
    ): mixed {
        try {
            return $operation();
        } catch (QueryException $exception) {
            if (! $this->estUneViolationUnicite($exception)) {
                throw $exception;
            }

            foreach ($correspondancesSupplementaires as $fragmentContrainte => [$codeSpecifique, $messageSpecifique]) {
                if (str_contains($exception->getMessage(), $fragmentContrainte)) {
                    throw new ConflitDonnees($codeSpecifique, $messageSpecifique);
                }
            }

            throw new ConflitDonnees($codeMetier, $message);
        }
    }

    private function estUneViolationUnicite(QueryException $exception): bool
    {
        $sqlState = (string) ($exception->errorInfo[0] ?? $exception->getCode());
        $driverCode = (int) ($exception->errorInfo[1] ?? 0);

        return $sqlState === '23505'
            || ($sqlState === '23000' && ($driverCode === 1062 || str_contains(strtolower($exception->getMessage()), 'duplicate')));
    }
}
