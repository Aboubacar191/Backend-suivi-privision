<?php

namespace Modules\Pilotage\Console\Commands;

use Illuminate\Console\Command;
use Modules\Core\Services\ActivationModule;
use Modules\Pilotage\Jobs\CalculerSuiviPeriode as CalculerSuiviPeriodeJob;
use Modules\Pilotage\Models\JeuHypotheses;

/**
 * ADR-L6-07 — PREMIERE TACHE PLANIFIEE DU PROJET, planifiee QUOTIDIENNEMENT
 * par le scheduler natif de Laravel (bootstrap/app.php withSchedule),
 * withoutOverlapping. NE CALCULE RIEN elle-meme : elle parcourt les
 * filiales dont le module pilotage est actif, y trouve les jeux de statut
 * 'actif', et DISPATCHE un job par couple (filiale, jeu) sur la file
 * 'default'. Accepte --filiale= et --jeu= pour le rejeu cible.
 *
 * SANS UTILISATEUR AUTHENTIFIE : le Global Scope FiltragePerimetreFiliale
 * ne filtre PAS ce chemin. Cette commande N'A DONC RIEN A DESACTIVER
 * (aucun withoutGlobalScope) — elle lit 'statut actif' sur l'ensemble de la
 * table, ce qui est le comportement VOULU (elle doit voir toutes les
 * filiales pour toutes les dispatcher), le cloisonnement REEL se faisant
 * DANS CHAQUE JOB, sur son propre filiale_id (ADR-L6-07).
 */
class CalculerSuiviPeriode extends Command
{
    protected $signature = 'pilotage:calculer-suivi-periode {--filiale= : Identifiant de filiale a cibler} {--jeu= : Identifiant de jeu d\'hypotheses a cibler}';

    protected $description = 'Dispatche un job de recalcul du suivi de periode par couple (filiale, jeu actif) — ADR-L6-07.';

    public function __construct(private readonly ActivationModule $activationModule)
    {
        parent::__construct();
    }

    public function handle(): int
    {
        $filialeId = $this->option('filiale');
        $jeuId = $this->option('jeu');

        $requete = JeuHypotheses::query()->where('statut', 'actif');

        if ($filialeId !== null) {
            $requete->where('filiale_id', (int) $filialeId);
        }

        if ($jeuId !== null) {
            $requete->where('id', (int) $jeuId);
        }

        $jeuxActifs = $requete->get(['id', 'filiale_id']);

        $nombreDispatches = 0;

        foreach ($jeuxActifs as $jeu) {
            if (! $this->activationModule->estActif($jeu->filiale_id, 'pilotage')) {
                continue;
            }

            CalculerSuiviPeriodeJob::dispatch($jeu->filiale_id, $jeu->getKey());
            $nombreDispatches++;
        }

        $this->info("pilotage:calculer-suivi-periode : {$nombreDispatches} job(s) mis en file sur {$jeuxActifs->count()} jeu(x) actif(s) examine(s).");

        return self::SUCCESS;
    }
}
