<?php

namespace Modules\Suivi;

use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;
use Modules\Core\Contracts\FournisseurComptesDetenus;
use Modules\Core\Contracts\FournisseurCouvertureDecisionnelle;
use Modules\Core\Events\ActiviteEnregistree;
use Modules\Core\Models\Piste;
use Modules\Suivi\Listeners\RecalculerCouvertureApresActivite;
use Modules\Suivi\Models\ActionSuivi;
use Modules\Suivi\Models\AffectationCompte;
use Modules\Suivi\Models\Article;
use Modules\Suivi\Models\DemandeAttribution;
use Modules\Suivi\Models\LigneDevis;
use Modules\Suivi\Models\ModeleDevis;
use Modules\Suivi\Models\SolutionExistante;
use Modules\Suivi\Models\SpectreDecision;
use Modules\Suivi\Models\SpectrePiste;
use Modules\Suivi\Models\TexteType;
use Modules\Suivi\Models\ValidationDevis;
use Modules\Suivi\Observers\CopieSpectreAlaCreationDePiste;
use Modules\Suivi\Policies\ActionSuiviPolicy;
use Modules\Suivi\Policies\AffectationComptePolicy;
use Modules\Suivi\Policies\ArticlePolicy;
use Modules\Suivi\Policies\ChargePortefeuillePolicy;
use Modules\Suivi\Policies\DemandeAttributionPolicy;
use Modules\Suivi\Policies\ExportPolicy;
use Modules\Suivi\Policies\LigneDevisPolicy;
use Modules\Suivi\Policies\ModeleEditionPolicy;
use Modules\Suivi\Policies\SolutionExistantePolicy;
use Modules\Suivi\Policies\SpectrePolicy;
use Modules\Suivi\Policies\TableauDeBordPolicy;
use Modules\Suivi\Policies\ValidationDevisPolicy;
use Modules\Suivi\Services\ChargePortefeuille;
use Modules\Suivi\Services\ComptesDetenus;
use Modules\Suivi\Services\ExportListe;
use Modules\Suivi\Services\SpectreDecisionProvider;
use Modules\Suivi\Services\TableauDeBord;

/**
 * Point d'entree du module suivi (app/Modules/Suivi) — CRM Groupe.
 *
 * RGL0-03 — enregistrement explicite de database/migrations/suivi, plage de
 * numerotation reservee 000200-000399 (docs/schema-donnees.md).
 *
 * RGL0-04 — interdiction non negociable : ce module ne reference JAMAIS la
 * chaine 'Modules\Pilotage' (aucun use, aucun nom pleinement qualifie, aucune
 * resolution dynamique de classe) et ne cree AUCUNE cle etrangere ni requete
 * vers le schema pilotage. Toute communication entre suivi et pilotage passe
 * exclusivement par les evenements de core (docs/architecture.md). Verifie
 * par un test dedie de non-couplage, CA-06
 * (tests/Unit/Architecture/IsolationSuiviPilotageTest.php).
 *
 * Prouve aussi le chargement PSR-4 de l'espace de noms Modules\Suivi (CA-03).
 */
class SuiviServiceProvider extends ServiceProvider
{
    /**
     * ARCHI-L3 § ADR-L3-02, ADR-L3-07 — le remplacement des liaisons de
     * repli posees par CoreServiceProvider se fait ICI, dans register(),
     * JAMAIS dans boot() : une liaison posee en boot() arrive apres les
     * resolutions faites pendant l'amorcage.
     */
    public function register(): void
    {
        $this->app->bind(FournisseurComptesDetenus::class, ComptesDetenus::class);
        $this->app->bind(FournisseurCouvertureDecisionnelle::class, SpectreDecisionProvider::class);
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(database_path('migrations/suivi'));

        // L4d-2 (ADR-L4-06 regle 7) — gabarit du PDF de devis, seule vue du
        // module a ce jour. Namespace 'suivi::' resolu vers
        // app/Modules/Suivi/resources/views (PSR-4 du module, meme
        // organisation que Models/Services/Policies), utilise par
        // Modules\Suivi\Services\GenerationPdfDevis
        // ('suivi::pdf.devis').
        $this->loadViewsFrom(app_path('Modules/Suivi/resources/views'), 'suivi');

        $this->enregistrerPolicies();

        // ADR-L3-04 — observer SYNCHRONE sur un modele de core, enregistre
        // par suivi (legal : un module ne reference que Core et lui-meme).
        // Inactif de fait quand SuiviServiceProvider n'est pas charge
        // (installation Pilocom seul).
        Piste::observe(CopieSpectreAlaCreationDePiste::class);

        // ADR-L3-01 — deuxieme declencheur de l'evenement de couverture.
        Event::listen(ActiviteEnregistree::class, RecalculerCouvertureApresActivite::class);
    }

    /**
     * ARCHI-L3 § ADR-L3-06 — les cinq Policies commerciales de L3,
     * decouvertes par reflexion sur Gate::policy() par les tests generiques
     * de monotonie/forme/discriminant (ecrits en L2).
     */
    private function enregistrerPolicies(): void
    {
        Gate::policy(AffectationCompte::class, AffectationComptePolicy::class);
        Gate::policy(DemandeAttribution::class, DemandeAttributionPolicy::class);
        Gate::policy(SpectreDecision::class, SpectrePolicy::class);
        Gate::policy(SpectrePiste::class, SpectrePolicy::class);
        Gate::policy(ActionSuivi::class, ActionSuiviPolicy::class);
        Gate::policy(SolutionExistante::class, SolutionExistantePolicy::class);

        // ARCHI-L4 § ADR-L4-08 — quatre Policies nouvelles. LigneDevisPolicy
        // est enregistree sur LigneDevis::class alors que ses DEUX methodes
        // operent sur le DEVIS PARENT (Modules\Core\Models\Devis) : c'est le
        // marqueur de classe attendu par Gate::authorize('ability',
        // [LigneDevis::class, $devis]), pas le type du second argument.
        Gate::policy(Article::class, ArticlePolicy::class);
        Gate::policy(LigneDevis::class, LigneDevisPolicy::class);
        Gate::policy(ValidationDevis::class, ValidationDevisPolicy::class);
        Gate::policy(ModeleDevis::class, ModeleEditionPolicy::class);
        Gate::policy(TexteType::class, ModeleEditionPolicy::class);

        // CORRECTIF (mission BACKEND-L3c2) — GET /suivi/portefeuilles/charge
        // passait par une verification de role portee a la main dans
        // ChargePortefeuilleController (CLAUDE.md § 3 viole). Enregistree
        // sur la classe de SERVICE (aucun modele Eloquent dedie n'existe
        // pour cette vue agregee) : Gate::policy() n'exige pas un modele.
        Gate::policy(ChargePortefeuille::class, ChargePortefeuillePolicy::class);

        // ARCHI-L7-ADDENDUM, ADR-L7-11 — meme patron : aucun modele Eloquent
        // dedie pour la vue de consolidation GET /suivi/tableaux-de-bord/
        // groupe. endpoints_de_L7_sans_policy = 0.
        Gate::policy(TableauDeBord::class, TableauDeBordPolicy::class);

        // L7e — x-exports « suivi » (EF-14.2). Meme patron : aucun modele
        // Eloquent dedie pour les cinq exports, un export n'autorise pas UNE
        // ligne mais TOUT UN ECRAN.
        Gate::policy(ExportListe::class, ExportPolicy::class);
    }
}
