<?php

use Illuminate\Support\Facades\Route;
use Modules\Core\Http\Controllers\ActiviteController;
use Modules\Core\Http\Controllers\AuthController;
use Modules\Core\Http\Controllers\CategorieSolutionController;
use Modules\Core\Http\Controllers\ContactController;
use Modules\Core\Http\Controllers\DevisController;
use Modules\Core\Http\Controllers\EquipeController;
use Modules\Core\Http\Controllers\FilialeController;
use Modules\Core\Http\Controllers\FonctionDecisionnelleController;
use Modules\Core\Http\Controllers\ModuleFilialeController;
use Modules\Core\Http\Controllers\MotifPerteController;
use Modules\Core\Http\Controllers\NotificationController;
use Modules\Core\Http\Controllers\OrigineContactController;
use Modules\Core\Http\Controllers\PerimetreController;
use Modules\Core\Http\Controllers\PisteController;
use Modules\Core\Http\Controllers\ProfilController;
use Modules\Core\Http\Controllers\TiersController;
use Modules\Core\Http\Controllers\TypeActiviteController;
use Modules\Core\Http\Controllers\UtilisateurController;
use Modules\Pilotage\Http\Controllers\BaremeController;
use Modules\Pilotage\Http\Controllers\BaremeEntreeController;
use Modules\Pilotage\Http\Controllers\CascadeController;
use Modules\Pilotage\Http\Controllers\EntreePipelineController;
use Modules\Pilotage\Http\Controllers\EvaluationController;
use Modules\Pilotage\Http\Controllers\ExportController as PilotageExportController;
use Modules\Pilotage\Http\Controllers\GrilleScoringController;
use Modules\Pilotage\Http\Controllers\HypothesesController;
use Modules\Pilotage\Http\Controllers\LigneOffreController;
use Modules\Pilotage\Http\Controllers\PipelineController;
use Modules\Pilotage\Http\Controllers\PisteEnAttenteEntreeController;
use Modules\Pilotage\Http\Controllers\PrevisionsController;
use Modules\Pilotage\Http\Controllers\ProbabiliteController;
use Modules\Pilotage\Http\Controllers\SuiviPeriodeController;
use Modules\Pilotage\Http\Controllers\TableauDeBordController as PilotageTableauDeBordController;
use Modules\Suivi\Http\Controllers\ActionSuiviController;
use Modules\Suivi\Http\Controllers\AffectationCompteController;
use Modules\Suivi\Http\Controllers\ArticleController;
use Modules\Suivi\Http\Controllers\ChargePortefeuilleController;
use Modules\Suivi\Http\Controllers\CouvertureController;
use Modules\Suivi\Http\Controllers\DemandeAttributionController;
use Modules\Suivi\Http\Controllers\ExportController;
use Modules\Suivi\Http\Controllers\LigneDevisController;
use Modules\Suivi\Http\Controllers\PdfDevisController;
use Modules\Suivi\Http\Controllers\SpectrePisteController;
use Modules\Suivi\Http\Controllers\SpectreTiersController;
use Modules\Suivi\Http\Controllers\TableauDeBordController;
use Modules\Suivi\Http\Controllers\ValidationDevisController;
use Modules\Suivi\Http\Controllers\VersionDevisController;

/*
|--------------------------------------------------------------------------
| Routes API — lots L1 (mission S4c) et L2 (mission L2c, couche HTTP)
|--------------------------------------------------------------------------
|
| .claude/orchestration/contrats/API-L1.json (29 routes) et API-L2.json
| (18 chemins, 25 operations) font foi : chemins repris a la lettre. Base
| /api/v1. AUCUNE route DELETE (RG-18/CA-24 en L1, RG-22/CA-40 en L2) :
| piste, activite, devis et tiers ne se suppriment pas, seul l'archivage
| (ou un correctif trace pour l'activite) en sort.
|
| Le bloc Tiers/Contacts/Pistes/Activites/Devis ci-dessous ne porte AUCUN
| middleware 'module:' : core est TOUJOURS vendu (CLAUDE.md, table des
| modules), a la difference de suivi/pilotage qui l'exigeront a partir de
| L3/L5 — meme raisonnement que le bloc L1 juste au-dessus.
|
*/

Route::prefix('v1')->group(function (): void {
    // --- Authentification (routes publiques, API-L1 security: []) ---
    Route::post('/auth/connexion', [AuthController::class, 'connexion']);
    Route::post('/auth/mot-de-passe/oubli', [AuthController::class, 'motDePasseOublie']);
    Route::post('/auth/mot-de-passe/reinitialisation', [AuthController::class, 'motDePasseReinitialisation']);

    // --- Amendement MOA du 17/09/2026 (docs/decisions.md) — API-L2.json,
    // extension x-livraison-bon-accord sur /devis/{id}/reponse. Point de
    // livraison de l'URL signee rendue par Devis.bon_accord_url.
    //
    // SEC-L4-01 (mission dev-backend, correctif de securite) — CETTE ROUTE
    // NE PORTAIT JUSQU'ICI QUE 'signed', SANS auth:sanctum. Consequence
    // mesuree : Auth::user() valait null a l'execution, ce qui DESACTIVE le
    // Global Scope Modules\Core\Models\Scopes\FiltragePerimetreFiliale (il
    // ne filtre pas quand l'utilisateur est null — comportement voulu pour
    // le contexte console, mais ici c'etait une route HTTP). Devis::
    // query()->find($id) rendait donc N'IMPORTE QUEL devis, de N'IMPORTE
    // QUELLE filiale, a quiconque detenait l'URL signee : le quatrieme
    // controle impose par le contrat (« devis appartenant aux filiales
    // autorisees, Global Scope ») n'etait, de fait, jamais applique. Que
    // cette route ait ete livree et validee en L2 ne la rendait pas saine :
    // cela rendait seulement la validation de L2 insuffisante sur ce point.
    //
    // CORRECTIF : 'auth:sanctum' AJOUTE, 'signed' CONSERVE — les deux se
    // cumulent, aucun ne remplace l'autre. Le client recupere desormais ce
    // fichier par un appel authentifie (fetch + blob), plus par un lien nu
    // pose tel quel dans le DOM : changement de contrat d'appel accepte
    // (mission SEC-L4-01).
    //
    // 'contexte.filiale' DELIBEREMENT ABSENT, ET C'EST UN CHOIX JUSTIFIE :
    // ce middleware n'existe que pour DESAMBIGUISER le perimetre d'un role
    // multi-filiale quand la requete ELLE-MEME ne designe aucune filiale
    // (listes, creations — RGL1-03). Ici {id} designe deja UN SEUL devis,
    // donc UNE SEULE filiale : le Global Scope (perimetreCommercial(),
    // qui s'applique de toute facon des que l'utilisateur est authentifie)
    // refuse deja tout devis hors du perimetre COMPLET de l'appelant,
    // multi-filiale ou non. Exiger X-Filiale-Id ici n'ajouterait donc AUCUN
    // cloisonnement supplementaire — le devis cible reste le meme, quelle
    // que soit la filiale annoncee dans l'en-tete — et alourdirait un simple
    // telechargement pour dirigeant_groupe/admin_groupe. PREUVE, pas
    // declaration : voir le test de cloisonnement croise (URL signee valide
    // d'un devis de la filiale A, appelee avec le jeton d'un utilisateur de
    // la filiale B -> 404) dans DevisBonAccordHttpTest et DevisPdfHttpTest.
    //
    // ROUTE HORS DU GROUPE 'module:suivi', INCHANGE : elle vit dans core,
    // l'inscrire sous module:suivi la rendrait inaccessible en installation
    // Pilocom seule.
    Route::get('/devis/{id}/bon-accord', [DevisController::class, 'bonAccord'])
        ->name('devis.bon-accord')
        ->middleware(['auth:sanctum', 'signed']);

    // --- L4d-1 (fermeture de fuite, ET-09/ADR-L4-07) — API-L4.json,
    // extension x-livraison-pdf ; API-L2.json ARB-L4-01 EXECUTE. Point de
    // livraison de l'URL signee rendue par Devis.pdf_url /
    // DevisResume.pdf_url. VIT DANS core et HORS DU GROUPE 'module:suivi' A
    // DESSEIN : la generation du PDF est une capacite du CRM (suivi), mais
    // la LIVRAISON est une capacite de core — l'inscrire sous module:suivi
    // la rendrait inaccessible en installation Pilocom seule.
    //
    // SEC-L4-01 — MEME DEFAUT EXACT, MEME CORRECTIF EXACT QUE
    // 'devis.bon-accord' juste au-dessus : 'auth:sanctum' AJOUTE, 'signed'
    // CONSERVE, 'contexte.filiale' toujours absent pour le meme motif (voir
    // le commentaire ci-dessus, valable au caractere pres ici — {id}
    // designe un seul devis, le Global Scope suffit, la preuve est le meme
    // test de cloisonnement croise dans DevisPdfHttpTest).
    Route::get('/devis/{id}/pdf', [DevisController::class, 'pdf'])
        ->name('devis.pdf')
        ->middleware(['auth:sanctum', 'signed']);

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

        // --- Lot L2 : Tiers (RG-21, RG-25, CA-31, CA-32, CA-36, CA-37) ---
        Route::get('/tiers', [TiersController::class, 'index']);
        Route::post('/tiers', [TiersController::class, 'store']);
        Route::get('/tiers/{id}', [TiersController::class, 'show']);
        Route::patch('/tiers/{id}', [TiersController::class, 'update']);
        Route::post('/tiers/{id}/archiver', [TiersController::class, 'archiver']);
        Route::post('/tiers/{id}/convertir', [TiersController::class, 'convertir']);
        Route::post('/tiers/{id}/conversion/valider', [TiersController::class, 'validerConversion']);

        // --- Lot L2 : Contacts ---
        Route::get('/tiers/{id}/contacts', [ContactController::class, 'index']);
        Route::post('/tiers/{id}/contacts', [ContactController::class, 'store']);
        Route::patch('/contacts/{id}', [ContactController::class, 'update']);

        // --- Lot L2 : Pistes (RG-02, RG-13, RG-16, RG-22, CA-33, CA-40, CA-41, CA-42) ---
        Route::get('/pistes', [PisteController::class, 'index']);
        Route::post('/pistes', [PisteController::class, 'store']);
        Route::get('/pistes/{id}', [PisteController::class, 'show']);
        Route::patch('/pistes/{id}', [PisteController::class, 'update']);
        Route::post('/pistes/{id}/statut', [PisteController::class, 'changerStatut']);
        Route::post('/pistes/{id}/porteur', [PisteController::class, 'changerPorteur']);

        // --- Lot L2 : Activites (RG-10, RG-22, CA-34, CA-40) ---
        Route::get('/activites', [ActiviteController::class, 'index']);
        Route::post('/activites', [ActiviteController::class, 'store']);
        Route::patch('/activites/{id}', [ActiviteController::class, 'update']);
        Route::post('/activites/{id}/correctif', [ActiviteController::class, 'correctif']);

        // --- Lot L2 : Devis, en-tete seul (RG-13, RG-22, ADR-L2-05, CA-35, CA-40) ---
        Route::get('/devis', [DevisController::class, 'index']);
        Route::post('/devis', [DevisController::class, 'store']);
        Route::get('/devis/{id}', [DevisController::class, 'show']);
        Route::post('/devis/{id}/emettre', [DevisController::class, 'emettre']);
        Route::post('/devis/{id}/reponse', [DevisController::class, 'reponse']);
    });
});

/*
|--------------------------------------------------------------------------
| L7d : notifications (mission L7d) — API-L7.json fait foi
|--------------------------------------------------------------------------
|
| SOUS auth:sanctum ET contexte.filiale SEUL — AUCUN middleware module: : les
| notifications existent dans les trois modes de deploiement (CRM seul,
| Pilocom seul, installation complete), les inscrire sous module:suivi ou
| module:pilotage les rendrait invisibles a une filiale qui n'a achete que
| l'autre produit. AUCUNE ROUTE DELETE (ADR-L7-06, seuil
| routes_DELETE_sous_notifications = 0) : une notification se lit puis se
| purge par la tache planifiee core:purger-notifications, elle ne se
| supprime pas a la main. ->whereNumber('id') SUR LE SEUL CHEMIN A {id} DE
| CE LOT : un {id} non numerique y est un 404, jamais un 500.
*/
Route::prefix('v1/notifications')->middleware(['auth:sanctum', 'contexte.filiale'])->group(function (): void {
    Route::get('/', [NotificationController::class, 'index']);
    Route::get('/compteur', [NotificationController::class, 'compteur']);
    Route::post('/lues', [NotificationController::class, 'marquerToutesLues']);
    Route::post('/{id}/lu', [NotificationController::class, 'marquerLu'])->whereNumber('id');
});

/*
|--------------------------------------------------------------------------
| Lot L3 : module suivi — portefeuilles (mission BACKEND-L3c1)
|--------------------------------------------------------------------------
|
| .claude/orchestration/contrats/API-L3.json fait foi. Middleware
| 'module:suivi' EN PREMIER — avant contexte.filiale et avant toute Policy
| (module inactif pour la filiale du contexte : 404, JAMAIS 403, sans quoi
| la reponse deviendrait un oracle de licence). AUCUNE route DELETE
| (RG-22, ADR-L3-05) : une affectation sort par /reaffecter ou /cloturer,
| une demande d'attribution par /decision — jamais par suppression.
|
| Perimetre de la mission BACKEND-L3c1 : affectations, reaffectation,
| cloture, charge de portefeuille, demandes d'attribution et leur decision.
|
| Mission BACKEND-L3c2 (seconde moitie) : spectre de decision (tiers et
| piste), couverture decisionnelle (RG-09) et actions de suivi (EF-5.7).
| AUCUNE route DELETE ici non plus (RG-22) : un spectre se REMPLACE par
| PUT, une action se termine ('realisee') ou s'annule ('annulee').
*/
Route::prefix('v1/suivi')->middleware(['auth:sanctum', 'module:suivi', 'contexte.filiale'])->group(function (): void {
    Route::get('/affectations', [AffectationCompteController::class, 'index']);
    Route::post('/affectations', [AffectationCompteController::class, 'store']);
    Route::post('/affectations/{id}/reaffecter', [AffectationCompteController::class, 'reaffecter']);
    Route::post('/affectations/{id}/cloturer', [AffectationCompteController::class, 'cloturer']);

    Route::get('/portefeuilles/charge', [ChargePortefeuilleController::class, 'index']);

    Route::get('/demandes-attribution', [DemandeAttributionController::class, 'index']);
    Route::post('/demandes-attribution', [DemandeAttributionController::class, 'store']);
    Route::post('/demandes-attribution/{id}/decision', [DemandeAttributionController::class, 'decision']);

    Route::get('/tiers/{id}/spectre', [SpectreTiersController::class, 'show']);
    Route::put('/tiers/{id}/spectre', [SpectreTiersController::class, 'remplacer']);

    Route::get('/pistes/{id}/spectre', [SpectrePisteController::class, 'show']);
    Route::put('/pistes/{id}/spectre', [SpectrePisteController::class, 'remplacer']);
    Route::get('/pistes/{id}/couverture', [CouvertureController::class, 'show']);

    Route::get('/actions', [ActionSuiviController::class, 'index']);
    Route::post('/actions', [ActionSuiviController::class, 'store']);
    Route::patch('/actions/{id}', [ActionSuiviController::class, 'update']);
    Route::post('/actions/{id}/realiser', [ActionSuiviController::class, 'realiser']);

    // Lot L4a (mission BACKEND-L4a) — catalogue d'articles.
    // .claude/orchestration/contrats/API-L4.json fait foi. AUCUNE route
    // DELETE (RG-22, RG-30) : un article sort par { actif: false } via
    // PATCH. import est reserve a responsable_commercial/dg_filiale, meme
    // Policy que la creation unitaire (ArticlePolicy::create).
    Route::get('/articles', [ArticleController::class, 'index']);
    Route::post('/articles', [ArticleController::class, 'store']);
    Route::post('/articles/import', [ArticleController::class, 'import']);
    Route::patch('/articles/{id}', [ArticleController::class, 'update'])->whereNumber('id');

    // Lot L4b (mission BACKEND-L4b) — lignes de devis, totaux, versions.
    // .claude/orchestration/contrats/API-L4.json fait foi. AUCUNE route
    // DELETE (RG-22) : le PUT des lignes d'un BROUILLON supprime
    // physiquement les lignes retirees en INTERNE au service (exception
    // NOMMEE et BORNEE, pas une operation HTTP). RG-33 : un devis fige sort
    // par POST .../version, jamais par une reecriture directe de ses
    // lignes (409 devis_non_modifiable, garde de service ET trigger
    // PostgreSQL).
    Route::get('/devis/{id}/lignes', [LigneDevisController::class, 'index'])->whereNumber('id');
    Route::put('/devis/{id}/lignes', [LigneDevisController::class, 'remplacer'])->whereNumber('id');
    Route::post('/devis/{id}/version', [VersionDevisController::class, 'store'])->whereNumber('id');

    // Lot L4c (mission BACKEND-L4c) — circuit de validation. API-L4 fait
    // foi. RG-31 (declenchement et separation des taches), RG-32
    // (numerotation A LA VALIDATION, jamais au brouillon, aucun numero
    // consomme par un rejet), RG-33 (un devis fige n'entre plus dans le
    // circuit). GET /validations-devis est un chemin AJOUTE par amendement
    // (ARB-L4-07, tracabilite en attente d'inscription dans API-L4) : LA
    // MEME table de roles que la decision, branche pour branche
    // (ValidationDevisPolicy::viewAny === ::valider).
    Route::get('/validations-devis', [ValidationDevisController::class, 'index']);
    Route::post('/devis/{id}/soumettre', [ValidationDevisController::class, 'soumettre'])->whereNumber('id');
    Route::post('/devis/{id}/validation', [ValidationDevisController::class, 'decider'])->whereNumber('id');

    // Lot L4d-2 (mission BACKEND-L4d-2) — generation du PDF du devis.
    // API-L4 fait foi (tag Document, ET-09, ET-12, RG-32, ADR-L4-02,
    // ADR-L4-06, ADR-L4-07). SOUS module:suivi : generer un PDF est une
    // capacite du CRM, a la difference de la LIVRAISON du fichier deja
    // genere (GET /api/v1/devis/{id}/pdf, nommee 'devis.pdf'), qui vit dans
    // core et hors de ce groupe (voir plus haut, x-livraison-pdf).
    Route::post('/devis/{id}/pdf', [PdfDevisController::class, 'generer'])->whereNumber('id');

    // Lot L7d (mission L7d) — API-L7.json fait foi. Tableaux de bord de
    // suivi (EF-12.1, EF-12.2) et indicateurs (EF-12.4). MEME GROUPE que le
    // reste du module suivi : module:suivi EN PREMIER (404 en installation
    // « Pilocom seul », jamais 403), contexte.filiale ENSUITE.
    Route::get('/tableaux-de-bord/commercial', [TableauDeBordController::class, 'commercial']);
    Route::get('/tableaux-de-bord/equipe', [TableauDeBordController::class, 'equipe']);
    Route::get('/indicateurs', [TableauDeBordController::class, 'indicateurs']);

    // Lot L7e (mission L7e) — x-exports « suivi » d'API-L7.json (EF-14.2,
    // ADR-L7-04, ARB-L7-07). CINQ ROUTES EXPLICITES, jamais une route a
    // segment variable. NON PUBLIEES DANS 'paths' d'API-L7.json (decision
    // ecrite, ARB-L7-07) mais REELLEMENT SOUS module:suivi -> contexte.
    // filiale, EXACTEMENT comme le reste du groupe : 404 en installation
    // « Pilocom seul », jamais 403 ; aucune route signee, aucun fichier
    // ecrit sur disque (ADR-L7-04).
    Route::get('/exports/prospects', [ExportController::class, 'prospects']);
    Route::get('/exports/pistes', [ExportController::class, 'pistes']);
    Route::get('/exports/activites', [ExportController::class, 'activites']);
    Route::get('/exports/actions', [ExportController::class, 'actions']);
    Route::get('/exports/devis', [ExportController::class, 'devis']);
});

/*
|--------------------------------------------------------------------------
| Lot L5 : module pilotage (mission BACKEND-L5c)
|--------------------------------------------------------------------------
|
| .claude/orchestration/contrats/API-L5.json fait foi. Middleware
| 'module:pilotage' EN PREMIER — avant contexte.filiale et avant toute
| Policy (module inactif pour la filiale du contexte : 404, JAMAIS 403,
| memes raisons qu'en L3). AUCUNE route DELETE (RG-P20) : une ligne d'offre
| se desactive, un bareme/une grille s'archive, une evaluation ni ne se
| modifie ni ne se supprime.
|
| PIEGE DE ROUTAGE (API-L5, explicite dans le contrat) :
| /pilotage/pistes/en-attente-entree DOIT etre declaree AVANT
| /pilotage/pistes/{id}/... — declaree apres, « en-attente-entree » serait
| capturee comme {id}. Ordre respecte ici ; ->whereNumber('id') sur chaque
| route a parametre est le FILET qui rend cet ordre indifferent.
*/
Route::prefix('v1/pilotage')->middleware(['auth:sanctum', 'module:pilotage', 'contexte.filiale'])->group(function (): void {
    Route::get('/lignes-offre', [LigneOffreController::class, 'index']);
    Route::post('/lignes-offre', [LigneOffreController::class, 'store']);
    Route::patch('/lignes-offre/{id}', [LigneOffreController::class, 'update'])->whereNumber('id');

    Route::get('/baremes', [BaremeController::class, 'index']);
    Route::post('/baremes/entree', [BaremeEntreeController::class, 'store']);
    Route::post('/baremes/scoring', [GrilleScoringController::class, 'store']);
    Route::post('/baremes/{id}/activer', [BaremeController::class, 'activer'])->whereNumber('id');

    // PIEGE DE ROUTAGE : avant /pistes/{id}/...
    Route::get('/pistes/en-attente-entree', [PisteEnAttenteEntreeController::class, 'index']);

    Route::post('/pistes/{id}/entree', [EntreePipelineController::class, 'store'])->whereNumber('id');
    Route::patch('/pistes/{id}/entree', [EntreePipelineController::class, 'update'])->whereNumber('id');
    Route::patch('/pistes/{id}/entree/base', [EntreePipelineController::class, 'corrigerBase'])->whereNumber('id');

    Route::get('/pistes/{id}/evaluations', [EvaluationController::class, 'index'])->whereNumber('id');
    Route::post('/pistes/{id}/evaluations', [EvaluationController::class, 'store'])->whereNumber('id');

    Route::get('/pistes/{id}/probabilite', [ProbabiliteController::class, 'show'])->whereNumber('id');

    Route::get('/pipeline', [PipelineController::class, 'index']);
});

/*
|--------------------------------------------------------------------------
| Lot L6 : module pilotage — hypotheses, cascade, suivi de periode
| (mission BACKEND-L6c)
|--------------------------------------------------------------------------
|
| .claude/orchestration/contrats/API-L6.json fait foi. MEME GROUPE DE
| MIDDLEWARE que L5 (module:pilotage EN PREMIER, avant contexte.filiale et
| toute Policy). AUCUNE ROUTE DELETE (RG-P20). AUCUNE ROUTE DE MODIFICATION
| ni DE REVISION n'est publiee (ECART-L6-01, ECART-L6-02, absentes a dessein
| de docs/api.md).
|
| PIEGE DE ROUTAGE EVITE : /pilotage/cascade (GET) et /pilotage/cascade/simuler
| (POST) partagent un prefixe mais pas de {id} — aucune ambiguite de
| resolution, les deux verbes HTTP et les deux segments distincts suffisent.
*/
Route::prefix('v1/pilotage')->middleware(['auth:sanctum', 'module:pilotage', 'contexte.filiale'])->group(function (): void {
    Route::get('/hypotheses', [HypothesesController::class, 'index']);
    Route::post('/hypotheses', [HypothesesController::class, 'store']);
    Route::post('/hypotheses/{id}/soumettre', [HypothesesController::class, 'soumettre'])->whereNumber('id');
    Route::post('/hypotheses/{id}/valider', [HypothesesController::class, 'valider'])->whereNumber('id');
    Route::get('/hypotheses/{id}/observe', [HypothesesController::class, 'observer'])->whereNumber('id');

    Route::get('/cascade', [CascadeController::class, 'show']);
    Route::post('/cascade/simuler', [CascadeController::class, 'simuler']);

    Route::get('/suivi-periode', [SuiviPeriodeController::class, 'show']);

    // Lot L7d (mission L7d) — API-L7.json fait foi. Tableaux de bord de
    // pilotage (EF-P8.1 a EF-P8.3) et evolution mensuelle (EF-P8.5). MEME
    // GROUPE que le reste du module pilotage : module:pilotage EN PREMIER
    // (404 en installation « CRM seul », jamais 403), contexte.filiale
    // ENSUITE.
    Route::get('/tableaux-de-bord/commercial', [PilotageTableauDeBordController::class, 'commercial']);
    Route::get('/tableaux-de-bord/responsable', [PilotageTableauDeBordController::class, 'responsable']);
    Route::get('/tableaux-de-bord/direction', [PilotageTableauDeBordController::class, 'direction']);
    Route::get('/evolution-mensuelle', [PilotageTableauDeBordController::class, 'evolutionMensuelle']);

    // Lot L7e (mission L7e) — x-exports « pilotage » d'API-L7.json
    // (EF-P8.6, ADR-L7-04, ARB-L7-07). TROIS ROUTES EXPLICITES. MEME
    // GROUPE que le reste du module pilotage : module:pilotage EN PREMIER
    // (404 en installation « CRM seul », jamais 403), contexte.filiale
    // ENSUITE.
    Route::get('/exports/pipeline', [PilotageExportController::class, 'pipeline']);
    Route::get('/exports/cascade', [PilotageExportController::class, 'cascade']);
    Route::get('/exports/suivi-mensuel', [PilotageExportController::class, 'suiviMensuel']);
});

/*
|--------------------------------------------------------------------------
| L7 : consolidation multi-filiales (mission L7c, ARCHI-L7-ADDENDUM,
| ADR-L7-11)
|--------------------------------------------------------------------------
|
| DEUX groupes DEDIES, chacun UNE SEULE route, portant le middleware NOUVEAU
| 'module.consolide:<module>' (Modules\Core\Http\Middleware\
| ModuleActifSurLePerimetre) EN PREMIER — jamais 'module:<module>'. Les
| middlewares 'module' et 'contexte.filiale' des groupes ci-dessus restent
| INCHANGES AU BIT PRES (CTRL-L7-A). AUCUNE autre route ne rejoint ces deux
| groupes, ni en L7 ni apres, sans un nouvel addendum
| (CTRL-L7-B2 = 2, CTRL-L7-B3 = 2).
|
| X-Filiale-Id RETRECIT la consolidation sur ces deux routes (regle
| renversee par ADR-L7-11) : le client qui veut le groupe ne l'envoie pas.
*/
Route::prefix('v1/suivi')->middleware(['auth:sanctum', 'module.consolide:suivi', 'contexte.filiale'])->group(function (): void {
    Route::get('/tableaux-de-bord/groupe', [TableauDeBordController::class, 'groupe']);
});

Route::prefix('v1/pilotage')->middleware(['auth:sanctum', 'module.consolide:pilotage', 'contexte.filiale'])->group(function (): void {
    Route::get('/previsions/groupe', [PrevisionsController::class, 'groupe']);
});
