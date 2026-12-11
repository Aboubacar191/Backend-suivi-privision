<?php

use Illuminate\Auth\AuthenticationException;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Modules\Core\Http\Middleware\ContexteFiliale;
use Modules\Core\Http\Middleware\EnTetesSecuriteHttp;
use Modules\Core\Http\Middleware\ModuleActif;
use Modules\Core\Http\Middleware\ModuleActifAvecRepliSurPerimetre;
use Modules\Core\Http\Middleware\ModuleActifSurLePerimetre;
use Modules\Core\Http\Middleware\ModuleActifSurPisteCiblee;
use Modules\Core\Services\JournalAudit;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withSchedule(function (Schedule $schedule): void {
        // ADR-L6-07 — PREMIERE TACHE PLANIFIEE DU PROJET. QUOTIDIENNE : une
        // frequence mensuelle (EF-P7.5 dit « chaque mois ») viderait EF-P7.7
        // de son sens (« alerter AU PASSAGE en Vigilance ou A risque, avant
        // qu'il ne soit trop tard »). withoutOverlapping() : deux executions
        // qui se chevaucheraient dispatcheraient deux fois les memes jobs —
        // sans consequence grace a l'idempotence de l'upsert, mais inutile.
        $schedule->command('pilotage:calculer-suivi-periode')
            ->daily()
            ->withoutOverlapping();

        // ARCHI-L7 § ADR-L7-06 -- PREMIERE SUPPRESSION PHYSIQUE PLANIFIEE DU
        // PROJET. QUOTIDIENNE, withoutOverlapping() ET onOneServer() (decision
        // point 4) : un DELETE planifie ne doit jamais s'executer deux fois en
        // parallele sur des noeuds differents.
        $schedule->command('core:purger-notifications')
            ->daily()
            ->withoutOverlapping()
            ->onOneServer();

        // RG-15, EF-11.13 — meme discipline que core:purger-notifications :
        // mutation directe (statut Emis -> Expire), jamais deux fois en
        // parallele sur des noeuds differents.
        $schedule->command('core:expirer-devis')
            ->daily()
            ->withoutOverlapping()
            ->onOneServer();

        // RG-26, EF-4.6 — meme discipline. QUOTIDIENNE : le delai se compte
        // en mois (24 par defaut), mais RG-15 ci-dessus impose deja une
        // frequence quotidienne et une seconde cadence pour ce seul job
        // ajouterait une variable sans gain mesurable.
        $schedule->command('core:basculer-ancien-client')
            ->daily()
            ->withoutOverlapping()
            ->onOneServer();
    })
    ->withMiddleware(function (Middleware $middleware): void {
        // CORRECTIF (2026-12-02) — ApplicationBuilder::withMiddleware()
        // enregistre par defaut redirectGuestsTo(fn () => route('login'))
        // AVANT d'executer cette closure (ApplicationBuilder.php:291) :
        // cette API n'a ni route 'login' ni vue web, et Authenticate::
        // redirectTo() n'appelle cette redirection QUE quand
        // $request->expectsJson() est FAUX (ex : requete sans en-tete
        // Accept: application/json, cas reel d'un navigateur ou d'un
        // appel curl minimal) — ce qui faisait planter CHAQUE requete non
        // authentifiee de ce type en 500 RouteNotFoundException, AVANT
        // meme d'atteindre le renderer AuthenticationException ci-dessous
        // qui rend pourtant deja le bon 401 JSON. redirectGuestsTo(null)
        // desactive cette redirection : authenticate() leve alors
        // systematiquement AuthenticationException, seul chemin desormais
        // possible, toujours intercepte par le renderer ci-dessous.
        $middleware->redirectGuestsTo(null);

        // P2-01/P3-01 — en-tetes de securite sur TOUTE reponse (web et api),
        // voir EnTetesSecuriteHttp pour le detail et la source de chaque
        // directive CSP.
        $middleware->append(EnTetesSecuriteHttp::class);

        // ARCHI-L1 § filtres_cumules, EC-04 — les alias sont enregistres
        // ici ; leur mise en groupe sur /api/v1 (auth:sanctum ->
        // contexte.filiale -> module:<nom>) est faite dans routes/api.php
        // (mission S4c).
        $middleware->alias([
            'module' => ModuleActif::class,
            'contexte.filiale' => ContexteFiliale::class,
            // ARCHI-L7-ADDENDUM, ADR-L7-11 decision (1) — cablage
            // MULTI-filiale de la MEME regle d'activation, reserve aux DEUX
            // routes de consolidation (CTRL-L7-B2 = 2). ModuleActif
            // ci-dessus reste INCHANGE AU BIT PRES (CTRL-L7-A).
            'module.consolide' => ModuleActifSurLePerimetre::class,
            // BUG-L7-04 (docs/decisions.md, 22/10/2026) — cablage HYBRIDE,
            // reserve EXCLUSIVEMENT a GET /suivi/indicateurs et GET /suivi/
            // indicateurs/evolution-mensuelle (routes/api.php, CTRL = 2
            // routes). ModuleActif ET ModuleActifSurLePerimetre ci-dessus
            // restent INCHANGES.
            'module.repli_perimetre' => ModuleActifAvecRepliSurPerimetre::class,
            // Correctif audit-UX F-12 — cablage RESERVE EXCLUSIVEMENT a
            // GET/POST /suivi/pistes/{id}/commentaires-supervision
            // (routes/api.php). ModuleActif ET ModuleActifAvecRepliSurPerimetre
            // ci-dessus restent INCHANGES.
            'module.piste_ciblee' => ModuleActifSurPisteCiblee::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );

        // ARCHI-L1 § standards.enveloppe_erreur — { message, code } sur
        // 401/403/404/409/429. Les exceptions metier du module core portent
        // deja leur propre render() avec le bon code (RG-06, EF-1.3, ...) ;
        // celles-ci couvrent les exceptions GENERIQUES du framework
        // (utilisateur non authentifie, Policy qui refuse sans exception
        // dediee, ModelNotFoundException d'un findOrFail), qui sinon
        // sortiraient sans le champ `code` exige par le contrat. Ce
        // mappage ne decide AUCUNE regle de gestion : il traduit un statut
        // HTTP deja determine par le framework en enveloppe conforme
        // (mission S4c, couche HTTP).
        $exceptions->render(fn (AuthenticationException $e, Request $request): JsonResponse => response()->json([
            'message' => 'Authentification requise.',
            'code' => 'EF-1.3',
        ], 401));

        // BUG-L1-02 (QA-L1) — le renderer etait enregistre sur
        // Illuminate\Auth\Access\AuthorizationException, mais
        // Handler::prepareException() la CONVERTIT en
        // Symfony\...\AccessDeniedHttpException AVANT que les renderers ne
        // soient consultes (meme mecanisme que ModelNotFoundException ->
        // NotFoundHttpException ci-dessous) : le callback ne correspondait
        // donc JAMAIS et le 403 d'une Policy sortait sans le champ `code`,
        // avec le message anglais par defaut de Laravel. On enregistre le
        // renderer sur le type REELLEMENT recu par le dispatcher.
        $exceptions->render(function (AccessDeniedHttpException $e, Request $request): JsonResponse {
            $message = $e->getMessage();

            return response()->json([
                'message' => $message !== '' && $message !== 'This action is unauthorized.'
                    ? $message
                    : 'Cette action n\'est pas autorisée.',
                'code' => 'RG-06',
            ], 403);
        });

        // Le renderer ModelNotFoundException a ete retire : il souffrait de
        // la MEME conversion prealable (ModelNotFoundException devient
        // NotFoundHttpException dans prepareException() avant tout
        // renderer), verifie par sonde avant suppression (QA-L1,
        // action_requise BUG-L1-02). Il n'a jamais ete atteint ; le
        // renderer NotFoundHttpException ci-dessous couvre deja les deux cas
        // (route absente ET findOrFail en echec) avec le meme code RGL1-02.
        //
        // Correctif audit-UX F-04 — getPrevious() recupere ICI la
        // ModelNotFoundException d'origine (conservee par
        // Handler::prepareException() avant la conversion decrite
        // ci-dessus) : c'est le SEUL endroit ou elle est encore accessible,
        // et donc le point d'entree unique pour journaliser un refus de
        // perimetre par Global Scope (Modules\Core\Services\JournalAudit::
        // journaliserSiRefusDeFiltragePerimetre(), docs/securite-droits.md
        // § 4). La reponse JSON reste BYTE-IDENTIQUE : aucun oracle ajoute.
        $exceptions->render(function (NotFoundHttpException $e, Request $request): JsonResponse {
            app(JournalAudit::class)->journaliserSiRefusDeFiltragePerimetre(
                $e->getPrevious(),
                $request->ip() ?? '',
            );

            return response()->json([
                'message' => 'Ressource introuvable.',
                'code' => 'RGL1-02',
            ], 404);
        });

        $exceptions->render(fn (ValidationException $e, Request $request): JsonResponse => response()->json([
            'message' => 'Les donnees sont invalides.',
            'errors' => $e->errors(),
        ], $e->status));
    })->create();
