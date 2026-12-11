<?php

namespace Modules\Core\Http\Requests\Concerns;

use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * PostgreSQL qualifie ses tables par schema (core_filiale, core_equipe...).
 * La regle Laravel 'exists:table,colonne' (et l'objet Rule::exists(), qui se
 * reduit a la MEME chaine via Stringable::__toString()) interprete tout
 * segment avant le DERNIER point comme un nom de CONNEXION
 * (Illuminate\Validation\Concerns\ValidatesAttributes::parseTable()) :
 * 'core_filiale' y est lu comme « connexion core, table filiale », qui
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

    /**
     * NOUVEAU en mission L2c — meme role que regleExiste(), mais via le
     * MODELE ELOQUENT (et non DB::table) : respecte le Global Scope de
     * cloisonnement par filiale (Modules\Core\Models\Scopes\FiltragePerimetreFiliale)
     * porte par tout modele utilisant Modules\Core\Models\Concerns\AppartientAFiliale
     * (core_tiers, core_piste, core_contact, core_devis, les cinq
     * referentiels...). L1 ne validait que des tables de STRUCTURE
     * (core_filiale, core_equipe, core_utilisateur), non cloisonnees par ce
     * Global Scope ; regleExiste() reste correcte pour elles. Un
     * identifiant d'une AUTRE filiale rend ici la meme erreur qu'un
     * identifiant inexistant — jamais un oracle d'enumeration inter-filiale
     * (CA-41).
     *
     * @param  class-string<Model>  $classeModele
     */
    protected function regleExisteDansLePerimetre(string $classeModele): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($classeModele): void {
            if ($value === null) {
                return;
            }

            if (! $classeModele::query()->whereKey($value)->exists()) {
                $fail("La valeur selectionnee pour :attribute n'existe pas.");
            }
        };
    }
}
