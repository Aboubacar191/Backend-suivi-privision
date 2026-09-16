<?php

namespace Modules\Core\Http\Requests\Concerns;

use Closure;
use Illuminate\Support\Facades\DB;

/**
 * PostgreSQL qualifie ses tables par schema (core.filiale, core.equipe...).
 * La regle Laravel 'exists:table,colonne' (et l'objet Rule::exists(), qui se
 * reduit a la MEME chaine via Stringable::__toString()) interprete tout
 * segment avant le DERNIER point comme un nom de CONNEXION
 * (Illuminate\Validation\Concerns\ValidatesAttributes::parseTable()) :
 * 'core.filiale' y est lu comme « connexion core, table filiale », qui
 * n'existe pas (InvalidArgumentException: Database connection [core] not
 * configured). CONSTATE a l'execution (mission S4c), pas suppose.
 *
 * Cette regle ferme le closure-rule de Laravel (signature (string $attribut,
 * mixed $valeur, Closure $echoue): void, admise nativement dans un tableau
 * de regles) plutot qu'un objet Rule::exists(), pour la meme raison que
 * EcritureOrdreRequest le fait deja pour la verification d'appartenance au
 * perimetre.
 */
trait ValideExistenceDeTable
{
    protected function regleExiste(string $table, string $colonne = 'id'): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($table, $colonne): void {
            if ($value === null) {
                return;
            }

            if (! DB::table($table)->where($colonne, $value)->exists()) {
                $fail("La valeur selectionnee pour :attribute n'existe pas.");
            }
        };
    }

    /**
     * Meme raison que regleExiste() : evite Rule::unique('core.xxx', ...),
     * qui se reduit lui aussi a une chaine 'unique:core.xxx,...' mal
     * interpretee par PostgreSQL (schema qualifie).
     */
    protected function regleUnique(string $table, string $colonne, ?int $ignorerId = null, string $colonneCle = 'id'): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($table, $colonne, $ignorerId, $colonneCle): void {
            if ($value === null) {
                return;
            }

            $requete = DB::table($table)->where($colonne, $value);

            if ($ignorerId !== null) {
                $requete->where($colonneCle, '!=', $ignorerId);
            }

            if ($requete->exists()) {
                $fail('La valeur pour :attribute est deja utilisee.');
            }
        };
    }
}
