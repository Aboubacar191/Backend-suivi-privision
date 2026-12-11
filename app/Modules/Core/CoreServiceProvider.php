<?php

namespace Modules\Core;

use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;
use Laravel\Sanctum\Sanctum;
use Modules\Core\Console\Commands\BasculerAncienClient;
use Modules\Core\Console\Commands\ExpirerDevis;
use Modules\Core\Console\Commands\PurgerNotifications;
use Modules\Core\Console\Commands\ReattribuerAdministrateurFilialeVersDgFiliale;
use Modules\Core\Contracts\EmetteurNotification;
use Modules\Core\Contracts\FournisseurComptesDetenus;
use Modules\Core\Contracts\FournisseurCouvertureDecisionnelle;
use Modules\Core\Contracts\FournisseurPortefeuillePistes;
use Modules\Core\Contracts\ResolveurParametreFiliale;
use Modules\Core\Models\Activite;
use Modules\Core\Models\CategorieSolution;
use Modules\Core\Models\Contact;
use Modules\Core\Models\Devis;
use Modules\Core\Models\Equipe;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\FonctionDecisionnelle;
use Modules\Core\Models\Groupe;
use Modules\Core\Models\JournalAudit;
use Modules\Core\Models\ModuleFiliale;
use Modules\Core\Models\MotifPerte;
use Modules\Core\Models\Notification;
use Modules\Core\Models\OrigineContact;
use Modules\Core\Models\Piste;
use Modules\Core\Models\Tiers;
use Modules\Core\Models\TypeActivite;
use Modules\Core\Models\Utilisateur;
use Modules\Core\Policies\ActivitePolicy;
use Modules\Core\Policies\ContactPolicy;
use Modules\Core\Policies\DevisPolicy;
use Modules\Core\Policies\EquipePolicy;
use Modules\Core\Policies\FilialePolicy;
use Modules\Core\Policies\GroupePolicy;
use Modules\Core\Policies\JournalAuditPolicy;
use Modules\Core\Policies\ModuleFilialePolicy;
use Modules\Core\Policies\NotificationPolicy;
use Modules\Core\Policies\PistePolicy;
use Modules\Core\Policies\ReferentielPolicy;
use Modules\Core\Policies\TiersPolicy;
use Modules\Core\Policies\UtilisateurPolicy;
use Modules\Core\Services\EmissionNotification;
use Modules\Core\Services\ParametresFilialeEnBase;
use Modules\Core\Services\PortefeuillePistes;
use Modules\Core\Services\Repli\ComptesDetenusIndisponibles;
use Modules\Core\Services\Repli\CouvertureIndisponible;

/**
 * Point d'entree du module core (app/Modules/Core).
 *
 * RGL0-03 — Laravel ne scanne pas les sous-dossiers de database/migrations :
 * chaque module enregistre explicitement le sien via loadMigrationsFrom().
 * core est le proprietaire du dictionnaire de donnees (docs/architecture.md) ;
 * ses migrations doivent se resoudre avant celles de suivi et de pilotage,
 * ce que garantit la plage de numerotation reservee 000001-000199
 * (docs/schema-donnees.md).
 *
 * Prouve aussi le chargement PSR-4 de l'espace de noms Modules\Core (CA-03) :
 * cette classe est instanciee par le conteneur au demarrage de l'application
 * (bootstrap/providers.php).
 */
class CoreServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // ARCHI-L1 § contrats_reportes.RG_23_et_EF_1_7, ADR-L1-07 — repli
        // d'origine jusqu'a ce que L2 (pistes) et L3 (comptes) remplacent la
        // liaison. core_piste appartient a Core (ADR-L0-11), sans dependre
        // d'aucun module optionnel : contrairement a FournisseurComptesDetenus
        // (rebranche dans SuiviServiceProvider), l'implementation reelle des
        // pistes est donc liee ICI MEME, dans Core. Correctif audit-UX F-11 :
        // le repli etait reste en place malgre core_piste existant depuis L2,
        // laissant RG-23 s'autoriser tacitement sur une verification
        // indeterminee plutot que de refuser.
        $this->app->bind(FournisseurPortefeuillePistes::class, PortefeuillePistes::class);
        $this->app->bind(FournisseurComptesDetenus::class, ComptesDetenusIndisponibles::class);

        // ARCHI-L3 § ADR-L3-02 — repli par defaut, jusqu'a ce que L3 (suivi)
        // remplace la liaison dans SuiviServiceProvider::register(). C'est le
        // comportement d'une installation « Pilocom seul » (EF-P1.5).
        $this->app->bind(FournisseurCouvertureDecisionnelle::class, CouvertureIndisponible::class);

        // ADR-L6-08, BUG-L6-01 — core_parametre_filiale est migree depuis
        // L4 (2026_09_18_000052) : le contrat est desormais lie a
        // l'implementation REELLE qui LIT la table, avec repli sur
        // Modules\Core\Services\Repli\ParametresFilialeParDefaut (le DEFAUT
        // COMPOSE, qui subsiste) quand la ligne d'une filiale est absente.
        // SINGLETON impose : la memoisation par filiale et par cle est
        // POUR LA DUREE DE LA REQUETE, jamais persistee entre requetes.
        $this->app->singleton(ResolveurParametreFiliale::class, ParametresFilialeEnBase::class);

        // ARCHI-L7 § ADR-L7-01 -- UNIQUE ecrivain de core_notification pour
        // tout le projet. suivi et pilotage n'injectent QUE cette interface
        // (jamais Modules\Core\Models\Notification directement) : c'est ce
        // qui maintient a zero, sans amenagement, les seuils
        // ecritures_de_suivi_dans_une_table_core et
        // ecritures_de_pilotage_dans_une_table_core.
        $this->app->bind(EmetteurNotification::class, EmissionNotification::class);
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(database_path('migrations/core'));

        // ARCHI-L7 § notifications.envoi_email -- gabarit du canal 'email',
        // seule vue du module a ce jour. Namespace 'core::' resolu vers
        // app/Modules/Core/resources/views (meme patron que
        // SuiviServiceProvider::boot() pour 'suivi::'), utilise par
        // Modules\Core\Mail\NotificationMail ('core::mail.notification').
        $this->loadViewsFrom(app_path('Modules/Core/resources/views'), 'core');

        $this->enregistrerPolicies();
        $this->configurerMotDePasse();
        $this->configurerGardeSanctum();
        $this->enregistrerCommandes();
    }

    /**
     * ADR-L6-07 (repris pour core en L7) — app/Modules/Core/Console/Commands
     * n'est pas le repertoire par defaut app/Console/Commands que Laravel
     * decouvre tout seul : l'enregistrement explicite est necessaire, meme
     * patron que Modules\Pilotage\PilotageServiceProvider::enregistrerCommandes().
     *
     * ReattribuerAdministrateurFilialeVersDgFiliale (14/10/2026) : commande
     * UNE FOIS, PAS planifiee (a la difference de PurgerNotifications) —
     * vehicule du correctif de donnees qui precede la suppression du role
     * administrateur_filiale de RolesSeeder. Reste enregistree apres son
     * execution (idempotente, inoffensive sur un rejeu).
     *
     * ExpirerDevis (RG-15) et BasculerAncienClient (RG-26) — meme patron
     * PLANIFIE que PurgerNotifications (bootstrap/app.php withSchedule).
     */
    private function enregistrerCommandes(): void
    {
        if ($this->app->runningInConsole()) {
            $this->commands([
                PurgerNotifications::class,
                ReattribuerAdministrateurFilialeVersDgFiliale::class,
                ExpirerDevis::class,
                BasculerAncienClient::class,
            ]);
        }
    }

    /**
     * ARCHI-L1 § filtres_cumules.filtre_3_role — une Policy par modele,
     * ReferentielPolicy enregistree cinq fois (ADR-L1-06).
     *
     * ARCHI-L1-ADDENDUM, ADR-L1-12 — core_perimetre_supervision N'A PAS de
     * Policy propre, VOLONTAIREMENT : l'autorisation de voir/gerer le
     * perimetre d'un utilisateur est deja portee, seule, par
     * UtilisateurPolicy::voirPerimetre/gererPerimetre (le sujet reel de
     * l'autorisation est l'utilisateur CIBLE, pas une ligne de perimetre).
     * PerimetreSupervisionPolicy en portait une copie STRICTEMENT
     * IDENTIQUE, jamais atteinte par aucune route (mesuree par sonde de
     * substitution, storage/app/qa-l1/C5-SONDE-POLICY.txt) : supprimee ici
     * plutot que maintenue morte. Un Gate::allows() sur
     * core_perimetre_supervision refuse donc par defaut pour TOUS les
     * roles (comportement Laravel standard, desormais teste explicitement —
     * voir tests/Feature/Core/PerimetreSupervisionSansPolicyTest.php).
     */
    private function enregistrerPolicies(): void
    {
        Gate::policy(Groupe::class, GroupePolicy::class);
        Gate::policy(Filiale::class, FilialePolicy::class);
        Gate::policy(Equipe::class, EquipePolicy::class);
        Gate::policy(Utilisateur::class, UtilisateurPolicy::class);
        Gate::policy(ModuleFiliale::class, ModuleFilialePolicy::class);

        Gate::policy(OrigineContact::class, ReferentielPolicy::class);
        Gate::policy(FonctionDecisionnelle::class, ReferentielPolicy::class);
        Gate::policy(CategorieSolution::class, ReferentielPolicy::class);
        Gate::policy(MotifPerte::class, ReferentielPolicy::class);
        Gate::policy(TypeActivite::class, ReferentielPolicy::class);

        // ARCHI-L2 § ADR-L2-02 — les cinq PREMIERES Policies commerciales du
        // projet. Leur decouverte par reflexion sur Gate::policy() est ce
        // qui alimente le test generique de monotonie
        // (seuils_qualite.policies_commerciales_couvertes_par_le_test_de_monotonie).
        Gate::policy(Tiers::class, TiersPolicy::class);
        Gate::policy(Contact::class, ContactPolicy::class);
        Gate::policy(Piste::class, PistePolicy::class);
        Gate::policy(Activite::class, ActivitePolicy::class);
        Gate::policy(Devis::class, DevisPolicy::class);

        // ARCHI-L7 § standards.forme_imposee_des_policies_commerciales.
        // la_policy_de_notification_est_l_exception_qui_confirme — seule
        // Policy de L7 adossee a un modele Eloquent reel (les quatre autres,
        // TableauDeBordPolicy et ExportPolicy de suivi et de pilotage, sont
        // enregistrees sur leur classe de Service).
        Gate::policy(Notification::class, NotificationPolicy::class);

        // Ecran s35 « Journal d'audit », ajoute le 2026-10-01 (decision
        // utilisateur). Voir JournalAuditPolicy pour la justification du
        // perimetre (admin_groupe, dg_filiale uniquement — administrateur_
        // filiale est supprime le 14/10/2026, voir RolesSeeder).
        Gate::policy(JournalAudit::class, JournalAuditPolicy::class);
    }

    /**
     * ARCHI-L1 § standards.mot_de_passe — une seule definition pour la
     * creation, le changement et la reinitialisation. PAS de uncompromised()
     * (dependance reseau sortante sur un chemin critique, incompatible
     * ET-04).
     */
    private function configurerMotDePasse(): void
    {
        Password::defaults(fn () => Password::min(12)
            ->mixedCase()
            ->numbers()
            ->symbols());
    }

    /**
     * ADR-L1-08, couche 2 — controle STRUCTUREL dans le garde : un jeton
     * dont le porteur est desactive cesse de fonctionner sur TOUTE route
     * authentifiee, presente et future, independamment du chemin d'ecriture
     * qui a pose actif=false (cas limite SPEC-L1).
     */
    private function configurerGardeSanctum(): void
    {
        Sanctum::authenticateAccessTokensUsing(
            fn ($accessToken, bool $isValid): bool => $isValid
                && $accessToken->tokenable instanceof Utilisateur
                && $accessToken->tokenable->actif === true
        );
    }
}
