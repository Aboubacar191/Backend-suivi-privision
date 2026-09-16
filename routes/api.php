<?php

use Illuminate\Support\Facades\Route;
use Modules\Core\Http\Controllers\AuthController;
use Modules\Core\Http\Controllers\CategorieSolutionController;
use Modules\Core\Http\Controllers\EquipeController;
use Modules\Core\Http\Controllers\FilialeController;
use Modules\Core\Http\Controllers\FonctionDecisionnelleController;
use Modules\Core\Http\Controllers\ModuleFilialeController;
use Modules\Core\Http\Controllers\MotifPerteController;
use Modules\Core\Http\Controllers\OrigineContactController;
use Modules\Core\Http\Controllers\PerimetreController;
use Modules\Core\Http\Controllers\ProfilController;
use Modules\Core\Http\Controllers\TypeActiviteController;
use Modules\Core\Http\Controllers\UtilisateurController;

/*
|--------------------------------------------------------------------------
| Routes API — lot L1 (mission S4c)
|--------------------------------------------------------------------------
|
| .claude/orchestration/contrats/API-L1.json fait foi : 29 routes, chemins
| repris a la lettre. Base /api/v1 (prefixe "api" pose par
| Application::withRouting() + prefixe "v1" ci-dessous). AUCUNE route
| DELETE (RG-18, CA-24). Les trois routes publiques (security: [] dans le
| contrat) sont hors du groupe auth:sanctum/contexte.filiale ; toutes les
| autres l'exigent. Aucune route /suivi ni /pilotage n'existe en L1 : le
| middleware module: n'est donc cable sur aucune route ici (RGL1-02
| s'appliquera a partir de L3/L5).
|
*/

Route::prefix('v1')->group(function (): void {
    // --- Authentification (routes publiques, API-L1 security: []) ---
    Route::post('/auth/connexion', [AuthController::class, 'connexion']);
    Route::post('/auth/mot-de-passe/oubli', [AuthController::class, 'motDePasseOublie']);
    Route::post('/auth/mot-de-passe/reinitialisation', [AuthController::class, 'motDePasseReinitialisation']);

    Route::middleware(['auth:sanctum', 'contexte.filiale'])->group(function (): void {
        Route::post('/auth/deconnexion', [AuthController::class, 'deconnexion']);

        // --- Profil ---
        Route::get('/moi', [ProfilController::class, 'moi']);

        // --- Organisation : filiales ---
        Route::get('/filiales', [FilialeController::class, 'index']);
        Route::post('/filiales', [FilialeController::class, 'store']);
        Route::patch('/filiales/{id}', [FilialeController::class, 'update']);

        // --- Modules ---
        Route::get('/filiales/{id}/modules', [ModuleFilialeController::class, 'index']);
        Route::put('/filiales/{id}/modules', [ModuleFilialeController::class, 'update']);

        // --- Organisation : equipes ---
        Route::get('/equipes', [EquipeController::class, 'index']);
        Route::post('/equipes', [EquipeController::class, 'store']);
        Route::patch('/equipes/{id}', [EquipeController::class, 'update']);

        // --- Utilisateurs ---
        Route::get('/utilisateurs', [UtilisateurController::class, 'index']);
        Route::post('/utilisateurs', [UtilisateurController::class, 'store']);
        Route::patch('/utilisateurs/{id}', [UtilisateurController::class, 'update']);
        Route::post('/utilisateurs/{id}/desactiver', [UtilisateurController::class, 'desactiver']);
        Route::get('/utilisateurs/{id}/perimetre', [PerimetreController::class, 'show']);
        Route::put('/utilisateurs/{id}/perimetre', [PerimetreController::class, 'update']);

        // --- Referentiels (ADR-L1-06 : un controleur abstrait, cinq routes) ---
        Route::get('/referentiels/origines-contact', [OrigineContactController::class, 'index']);
        Route::post('/referentiels/origines-contact', [OrigineContactController::class, 'store']);
        Route::put('/referentiels/origines-contact/ordre', [OrigineContactController::class, 'reordonner']);
        Route::patch('/referentiels/origines-contact/{id}', [OrigineContactController::class, 'update']);

        Route::get('/referentiels/fonctions-decisionnelles', [FonctionDecisionnelleController::class, 'index']);
        Route::post('/referentiels/fonctions-decisionnelles', [FonctionDecisionnelleController::class, 'store']);
        Route::put('/referentiels/fonctions-decisionnelles/ordre', [FonctionDecisionnelleController::class, 'reordonner']);
        Route::patch('/referentiels/fonctions-decisionnelles/{id}', [FonctionDecisionnelleController::class, 'update']);

        Route::get('/referentiels/categories-solution', [CategorieSolutionController::class, 'index']);
        Route::post('/referentiels/categories-solution', [CategorieSolutionController::class, 'store']);
        Route::put('/referentiels/categories-solution/ordre', [CategorieSolutionController::class, 'reordonner']);
        Route::patch('/referentiels/categories-solution/{id}', [CategorieSolutionController::class, 'update']);

        Route::get('/referentiels/motifs-perte', [MotifPerteController::class, 'index']);
        Route::post('/referentiels/motifs-perte', [MotifPerteController::class, 'store']);
        Route::put('/referentiels/motifs-perte/ordre', [MotifPerteController::class, 'reordonner']);
        Route::patch('/referentiels/motifs-perte/{id}', [MotifPerteController::class, 'update']);

        Route::get('/referentiels/types-activite', [TypeActiviteController::class, 'index']);
        Route::post('/referentiels/types-activite', [TypeActiviteController::class, 'store']);
        Route::put('/referentiels/types-activite/ordre', [TypeActiviteController::class, 'reordonner']);
        Route::patch('/referentiels/types-activite/{id}', [TypeActiviteController::class, 'update']);
    });
});
