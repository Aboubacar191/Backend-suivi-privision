<?php

namespace Database\Migrations\Concerns;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Deploiement sur hebergement partage MariaDB (11.8), decouvert le 2026-12-11 :
 * MariaDB ne supporte, sous AUCUNE version, la syntaxe d'index fonctionnel
 * de MySQL 8 (CREATE INDEX idx ON table ((expression))) — erreur de syntaxe
 * SQL 1064. Sur MariaDB, ce trait cree a la place une COLONNE GENEREE
 * (virtualAs) portant l'expression, puis indexe CETTE colonne : resultat
 * strictement equivalent (meme contrainte d'unicite appliquee par le SGBD),
 * sans dupliquer la migration par moteur. Sur MySQL, le comportement
 * d'origine (index fonctionnel direct) est inchange.
 */
trait IndexFonctionnelCompatibleMariaDb
{
    private static ?bool $estMariaDbCache = null;

    protected function estMariaDb(): bool
    {
        if (self::$estMariaDbCache === null) {
            $version = (string) DB::selectOne('select version() as v')->v;
            self::$estMariaDbCache = str_contains($version, 'MariaDB');
        }

        return self::$estMariaDbCache;
    }

    /**
     * $parties : liste ORDONNEE des parties de l'index, chacune soit le nom
     * d'une colonne existante (chaine), soit la description d'une expression
     * a materialiser en colonne generee sur MariaDB :
     * ['expr' => <expression SQL>, 'nom' => <nom de la colonne generee>,
     *  'type' => <methode Blueprint, ex. 'string:150' ou 'unsignedBigInteger'>].
     *
     * @param  list<string|array{expr: string, nom: string, type?: string}>  $parties
     */
    protected function creerIndexUniqueFonctionnel(string $table, string $nomIndex, array $parties): void
    {
        if ($this->estMariaDb()) {
            Schema::table($table, function (Blueprint $t) use ($parties): void {
                foreach ($parties as $partie) {
                    if (! is_array($partie)) {
                        continue;
                    }

                    $type = $partie['type'] ?? 'string:150';
                    [$methode, $longueur] = str_contains($type, ':') ? explode(':', $type, 2) : [$type, null];

                    // nullable() systematique : la plupart de ces expressions sont des
                    // "CASE WHEN ... END" (ELSE implicite = NULL) — une colonne generee
                    // NOT NULL par defaut romprait au premier INSERT qui tombe dans cette
                    // branche. Sans cout pour les expressions qui ne produisent jamais
                    // NULL (ex. lower(colonne_not_null)) : la colonne reste simplement
                    // nullable sans jamais stocker de NULL en pratique.
                    $longueur === null
                        ? $t->{$methode}($partie['nom'])->nullable()->virtualAs($partie['expr'])
                        : $t->{$methode}($partie['nom'], (int) $longueur)->nullable()->virtualAs($partie['expr']);
                }
            });

            $colonnes = implode(', ', array_map(
                static fn (string|array $p): string => is_array($p) ? $p['nom'] : $p,
                $parties,
            ));

            DB::statement("CREATE UNIQUE INDEX {$nomIndex} ON {$table} ({$colonnes})");

            return;
        }

        $colonnes = implode(', ', array_map(
            static fn (string|array $p): string => is_array($p) ? "({$p['expr']})" : $p,
            $parties,
        ));

        DB::statement("CREATE UNIQUE INDEX {$nomIndex} ON {$table} ({$colonnes})");
    }
}
