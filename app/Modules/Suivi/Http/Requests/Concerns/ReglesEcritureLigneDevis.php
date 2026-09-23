<?php

namespace Modules\Suivi\Http\Requests\Concerns;

use Closure;

/**
 * API-L4 components.schemas.EcritureLigneDevis — regles de FORME communes au
 * PUT /suivi/devis/{id}/lignes. Memes bornes qu'ARCHI-L4 modele_donnees,
 * memes conventions de conversion SANS FLOTTANT que Modules\Suivi\Services\
 * CalculDevis et Modules\Suivi\Http\Requests\Concerns\ReglesEcritureArticle
 * (chaque fichier porte SA PROPRE conversion, convention deja etablie par le
 * projet plutot qu'un helper partage).
 */
trait ReglesEcritureLigneDevis
{
    /**
     * decimal(10,2) CHECK > 0 — quantite : chaine decimale a AU PLUS deux
     * decimales, STRICTEMENT positive (zero est une ligne qu'il faut
     * retirer, pas neutraliser).
     */
    protected function regleQuantiteValide(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            if (! is_string($value) || preg_match('/^[0-9]{1,8}(\.[0-9]{1,2})?$/', $value) !== 1) {
                $fail('La quantite doit etre une chaine decimale a au plus deux decimales.');

                return;
            }

            if ($this->centiemes($value) <= 0) {
                $fail('La quantite doit etre strictement positive.');
            }
        };
    }

    /**
     * decimal(5,2) BETWEEN 0 AND 100 — remise_pct, taux_tva, remise_globale.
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
}
