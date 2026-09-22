<?php

namespace Modules\Pilotage;

use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use Modules\Core\Events\ActiviteEnregistree;
use Modules\Core\Events\Contracts\SortieDePiste;
use Modules\Core\Events\DevisAccepte;
use Modules\Core\Events\DevisEmis;
use Modules\Core\Events\PisteQualifiee;
use Modules\Core\Events\SpectreMisAJour;
use Modules\Pilotage\Listeners\EnregistrerCaSigne;
use Modules\Pilotage\Listeners\EvaluerRdvQualifie;
use Modules\Pilotage\Listeners\MajCritereSpectre;
use Modules\Pilotage\Listeners\MajValeurPiste;
use Modules\Pilotage\Listeners\OuvrirEntreePipeline;
use Modules\Pilotage\Listeners\SortirDuPipeline;

/**
 * Point d'entree du module pilotage (app/Modules/Pilotage) — Pilocom.
 *
 * RGL0-03 — enregistrement explicite de database/migrations/pilotage, plage
 * de numerotation reservee 000400-000599 (docs/schema-donnees.md).
 *
 * RGL0-04 — interdiction non negociable : ce module ne reference JAMAIS la
 * chaine 'Modules\Suivi' (aucun use, aucun nom pleinement qualifie, aucune
 * resolution dynamique de classe) et ne cree AUCUNE cle etrangere ni requete
 * vers le schema suivi. Toute communication entre suivi et pilotage passe
 * exclusivement par les evenements de core (docs/architecture.md). Verifie
 * par un test dedie de non-couplage, CA-06
 * (tests/Unit/Architecture/IsolationSuiviPilotageTest.php).
 *
 * Prouve aussi le chargement PSR-4 de l'espace de noms Modules\Pilotage (CA-03).
 */
class PilotageServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        //
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(database_path('migrations/pilotage'));

        $this->enregistrerEcouteurs();
    }

    /**
     * ADR-L5-05 — les six ecouteurs de pilotage, enregistres sur les
     * evenements de Modules\Core\Events. SortirDuPipeline s'enregistre sur
     * l'INTERFACE Modules\Core\Events\Contracts\SortieDePiste (commune a
     * PistePerdue et PisteAbandonnee) : le dispatcher Laravel resout les
     * ecouteurs des interfaces implementees par l'evenement recu.
     */
    private function enregistrerEcouteurs(): void
    {
        Event::listen(PisteQualifiee::class, OuvrirEntreePipeline::class);
        Event::listen(ActiviteEnregistree::class, EvaluerRdvQualifie::class);
        Event::listen(DevisEmis::class, MajValeurPiste::class);
        Event::listen(DevisAccepte::class, EnregistrerCaSigne::class);
        Event::listen(SortieDePiste::class, SortirDuPipeline::class);
        Event::listen(SpectreMisAJour::class, MajCritereSpectre::class);
    }
}
