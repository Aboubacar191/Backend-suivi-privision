<?php

namespace Modules\Pilotage\Http\Requests\Concerns;

use Closure;

/**
 * Mission BACKEND-L5c — meme regle que Modules\Suivi\Http\Requests\Concerns\
 * ValideChaineNonVide, DUPLIQUEE ICI et non importee : un module ne
 * reference que Core et lui-meme (CLAUDE.md), jamais un module frere.
 * « required » seul laisse passer une chaine de seuls espaces ; cette
 * fermeture l'anticipe en 422 DE FORME, avant que la base n'ait a refuser un
 * CHECK btrim(...) <> '' en 500 inexploitable.
 */
trait ValideChaineNonVide
{
    protected function regleNonVideApresTrim(string $message): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($message): void {
            if (is_string($value) && trim($value) === '') {
                $fail($message);
            }
        };
    }
}
