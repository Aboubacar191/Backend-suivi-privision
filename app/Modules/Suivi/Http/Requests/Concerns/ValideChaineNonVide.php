<?php

namespace Modules\Suivi\Http\Requests\Concerns;

use Closure;

/**
 * Mission BACKEND-L3c1 — RG-28 (objectif) et RG-29 (justification) exigent
 * une chaine NON VIDE APRES TRIM, pas seulement 'required' (qui laisse
 * passer une chaine de seuls espaces). Meme regle portee EN BASE par un
 * CHECK btrim(...) <> '' (RG-28) : cette regle de FORME l'anticipe en 422,
 * avant que la base n'ait a la refuser en 500 non exploitable.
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
