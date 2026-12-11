<?php

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\DB;
use Modules\Core\Models\Devis;
use Modules\Suivi\Services\NumerotationDevis;

/**
 * ARCHI-L4 § ADR-L4-02 — script AUTONOME (hors app/, jamais charge par
 * l'application), utilise EXCLUSIVEMENT par
 * tests/Feature/Suivi/Services/NumerotationDevisTest.php pour prouver le
 * protocole SOUS CONCURRENCE REELLE : des PROCESSUS PHP DISTINCTS, chacun
 * son propre bootstrap Laravel et sa propre connexion PostgreSQL — pas une
 * simulation sequentielle dans le processus de test. C'est le meme principe
 * que la mesure d'ARCHI-L4 du 17/09/2026 (docs/tests.md ligne 52 : «
 * sequence sans trou sous 50 validations concurrentes »).
 *
 * Usage : php allouer-numero-devis.php <devisId> [--echouer]
 *
 * Sortie stdout, UNE seule ligne :
 *   - le numero alloue, si la transaction est COMMISE ;
 *   - 'ROLLBACK' si --echouer force l'annulation APRES allocation (preuve
 *     qu'un rang alloue puis annule ne laisse NI trou NI numero fantome) ;
 *   - 'ERREUR:<message>' pour toute autre exception (ne doit jamais
 *     survenir dans le scenario nominal du test).
 *
 * Contexte CONSOLE, sans utilisateur authentifie : Modules\Core\Models\
 * Scopes\FiltragePerimetreFiliale ne filtre alors AUCUNE ligne (cas limite
 * documente dans ce Scope), exactement comme une commande artisan ou un
 * seeder — Devis::findOrFail() fonctionne donc sans Auth::user().
 */

require __DIR__.'/../../../vendor/autoload.php';

/** @var Application $app */
$app = require __DIR__.'/../../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

if (! isset($argv)) {
    fwrite(STDERR, "ERREUR: \$argv indisponible (register_argc_argv desactive, ou script execute hors CLI).\n");
    exit(1);
}

$devisId = (int) ($argv[1] ?? 0);
$echouer = in_array('--echouer', $argv, true);

try {
    $sortie = DB::transaction(function () use ($devisId, $echouer): string {
        $devis = Devis::query()->findOrFail($devisId);
        $numero = (new NumerotationDevis)->attribuer($devis);

        if ($echouer) {
            throw new RuntimeException('Echec simule APRES allocation (preuve du ROLLBACK sans trou).');
        }

        return $numero;
    }, 5);

    fwrite(STDOUT, $sortie);
} catch (Throwable $exception) {
    fwrite(STDOUT, $echouer ? 'ROLLBACK' : 'ERREUR:'.$exception->getMessage());
}
