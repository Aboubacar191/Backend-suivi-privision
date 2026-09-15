<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Modules\Core\Http\Middleware\ContexteFiliale;
use Modules\Core\Http\Middleware\ModuleActif;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // ARCHI-L1 § filtres_cumules, EC-04 — les alias sont enregistres
        // ici ; leur mise en groupe sur /api/v1 (auth:sanctum ->
        // contexte.filiale -> module:<nom>) releve du contrat d'API et des
        // routes, hors perimetre de ce lot (S4p_c).
        $middleware->alias([
            'module' => ModuleActif::class,
            'contexte.filiale' => ContexteFiliale::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
