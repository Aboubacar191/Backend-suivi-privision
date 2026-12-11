<?php

namespace Modules\Pilotage;

use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;
use Modules\Core\Events\ActiviteEnregistree;
use Modules\Core\Events\Contracts\SortieDePiste;
use Modules\Core\Events\DevisAccepte;
use Modules\Core\Events\DevisEmis;
use Modules\Core\Events\PisteQualifiee;
use Modules\Core\Events\SpectreMisAJour;
use Modules\Pilotage\Console\Commands\CalculerSuiviPeriode;
use Modules\Pilotage\Listeners\EnregistrerCaSigne;
use Modules\Pilotage\Listeners\EvaluerRdvQualifie;
use Modules\Pilotage\Listeners\MajCritereSpectre;
use Modules\Pilotage\Listeners\MajValeurPiste;
use Modules\Pilotage\Listeners\OuvrirEntreePipeline;
use Modules\Pilotage\Listeners\SortirDuPipeline;
use Modules\Pilotage\Models\BaremeEntree;
use Modules\Pilotage\Models\EntreePipeline;
use Modules\Pilotage\Models\Evaluation;
use Modules\Pilotage\Models\GrilleScoring;
use Modules\Pilotage\Models\JeuHypotheses;
use Modules\Pilotage\Models\LigneOffre;
use Modules\Pilotage\Models\ProbabiliteHistorique;
use Modules\Pilotage\Policies\BaremeEntreePolicy;
use Modules\Pilotage\Policies\EntreePipelinePolicy;
use Modules\Pilotage\Policies\EvaluationPolicy;
use Modules\Pilotage\Policies\ExportPolicy;
use Modules\Pilotage\Policies\GrilleScoringPolicy;
use Modules\Pilotage\Policies\JeuHypothesesPolicy;
use Modules\Pilotage\Policies\LigneOffrePolicy;
use Modules\Pilotage\Policies\ProbabiliteHistoriquePolicy;
use Modules\Pilotage\Policies\TableauDeBordPolicy;
use Modules\Pilotage\Services\ExportPilotage;
use Modules\Pilotage\Services\TableauDeBord;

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

        // Ajoute le 2026-10-05 — gabarit de la synthese PDF du tableau de
        // bord de direction (Modules\Pilotage\Services\SynthesePdf), meme
        // organisation que Modules\Suivi\SuiviServiceProvider pour le PDF de
        // devis ('suivi::pdf.devis') : namespace 'pilotage::' resolu vers
        // app/Modules/Pilotage/resources/views (PSR-4 du module).
        $this->loadViewsFrom(app_path('Modules/Pilotage/resources/views'), 'pilotage');

        $this->enregistrerEcouteurs();

        $this->enregistrerPolicies();

        $this->enregistrerCommandes();
    }

    /**
     * ADR-L6-07 — app/Modules/Pilotage/Console/Commands n'est pas le
     * repertoire par defaut app/Console/Commands que Laravel decouvre tout
     * seul (BUG-L6-04, deux repertoires nouveaux signales dans
     * ARCHI-L6 § conventions.deux_repertoires_nouveaux_dans_l_arborescence) :
     * l'enregistrement explicite est donc necessaire.
     */
    private function enregistrerCommandes(): void
    {
        if ($this->app->runningInConsole()) {
            $this->commands([
                CalculerSuiviPeriode::class,
            ]);
        }
    }

    /**
     * ARCHI-L5 § ADR-L5-07 — les six Policies commerciales de L5, plus
     * ADR-L6-09 : JeuHypothesesPolicy, UNIQUE Policy de L6 (cascade et suivi
     * de periode autorises PAR DELEGATION au jeu parent, mission HTTP
     * separee).
     */
    private function enregistrerPolicies(): void
    {
        Gate::policy(LigneOffre::class, LigneOffrePolicy::class);
        Gate::policy(BaremeEntree::class, BaremeEntreePolicy::class);
        Gate::policy(GrilleScoring::class, GrilleScoringPolicy::class);
        Gate::policy(EntreePipeline::class, EntreePipelinePolicy::class);
        Gate::policy(Evaluation::class, EvaluationPolicy::class);
        Gate::policy(ProbabiliteHistorique::class, ProbabiliteHistoriquePolicy::class);
        Gate::policy(JeuHypotheses::class, JeuHypothesesPolicy::class);

        // ARCHI-L7-ADDENDUM, ADR-L7-11 — meme patron : aucun modele Eloquent
        // dedie pour la vue de consolidation GET /pilotage/previsions/groupe.
        // endpoints_de_L7_sans_policy = 0.
        Gate::policy(TableauDeBord::class, TableauDeBordPolicy::class);

        // L7e — x-exports « pilotage » (EF-P8.6). Meme patron : aucun modele
        // Eloquent dedie pour les trois exports.
        Gate::policy(ExportPilotage::class, ExportPolicy::class);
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
