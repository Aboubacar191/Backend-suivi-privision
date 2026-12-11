<?php

namespace Modules\Core\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * La regle Laravel native 'boolean' n'accepte QUE {true, false, 0, 1, '0', '1'}
 * (Illuminate\Validation\Concerns\ValidatesAttributes::validateBoolean) — PAS
 * les chaines 'true'/'false' qu'un client HTTP envoie naturellement dans une
 * chaine de requete (Angular HttpParams, fetch, curl -G...). Sans cette regle,
 * chaque filtre booleen de type ?actif=true/?score_perime=true rendait un 422
 * DE FORME sur toute requete legitime — deja identifie et contourne au cas par
 * cas dans Modules\Core\Http\Controllers\ContactController::index(), jamais
 * propage aux autres filtres de liste. Ici pour que $request->boolean(...)
 * (qui, lui, accepte deja 'true'/'false') soit precede d'une validation
 * cohérente avec ce qu'il accepte reellement, sans perdre le 422 DE FORME sur
 * une vraie valeur invalide (ex. ?actif=peut-etre).
 */
class BooleenRequete implements ValidationRule
{
    /** @var list<mixed> */
    private const ACCEPTABLES = [true, false, 0, 1, '0', '1', 'true', 'false'];

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! in_array($value, self::ACCEPTABLES, true)) {
            $fail('validation.boolean')->translate();
        }
    }
}
