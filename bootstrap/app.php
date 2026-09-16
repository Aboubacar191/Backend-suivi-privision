<?php

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Modules\Core\Http\Middleware\ContexteFiliale;
use Modules\Core\Http\Middleware\ModuleActif;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // ARCHI-L1 § filtres_cumules, EC-04 — les alias sont enregistres
        // ici ; leur mise en groupe sur /api/v1 (auth:sanctum ->
        // contexte.filiale -> module:<nom>) est faite dans routes/api.php
        // (mission S4c).
        $middleware->alias([
            'module' => ModuleActif::class,
            'contexte.filiale' => ContexteFiliale::class,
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

        $exceptions->render(fn (AuthorizationException $e, Request $request): JsonResponse => response()->json([
            'message' => $e->getMessage() !== '' ? $e->getMessage() : 'Cette action n\'est pas autorisee.',
            'code' => 'RG-06',
        ], 403));

        $exceptions->render(fn (ModelNotFoundException $e, Request $request): JsonResponse => response()->json([
            'message' => 'Ressource introuvable.',
            'code' => 'RGL1-02',
        ], 404));

        $exceptions->render(fn (NotFoundHttpException $e, Request $request): JsonResponse => response()->json([
            'message' => 'Ressource introuvable.',
            'code' => 'RGL1-02',
        ], 404));

        $exceptions->render(fn (ValidationException $e, Request $request): JsonResponse => response()->json([
            'message' => 'Les donnees sont invalides.',
            'errors' => $e->errors(),
        ], $e->status));
    })->create();
