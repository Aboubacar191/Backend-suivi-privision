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
use Modules\Core\Http\Controllers\GroupeController;
use Modules\Core\Http\Controllers\JournalAuditController;
use Modules\Core\Http\Controllers\ModuleFilialeController;
use Modules\Core\Http\Controllers\MotifPerteController;
use Modules\Core\Http\Controllers\NotificationController;
use Modules\Core\Http\Controllers\OrigineContactController;
use Modules\Core\Http\Controllers\ParametreFilialeController;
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
use Modules\Suivi\Http\Controllers\CommentaireSupervisionController;
use Modules\Suivi\Http\Controllers\CouvertureController;
use Modules\Suivi\Http\Controllers\DemandeAttributionController;
use Modules\Suivi\Http\Controllers\DocumentPisteController;
use Modules\Suivi\Http\Controllers\ExportController;
use Modules\Suivi\Http\Controllers\LigneDevisController;
use Modules\Suivi\Http\Controllers\ModeleDevisController;
use Modules\Suivi\Http\Controllers\PdfDevisController;
use Modules\Suivi\Http\Controllers\PlanningController;
use Modules\Suivi\Http\Controllers\QualificationTiersController;
use Modules\Suivi\Http\Controllers\SolutionExistanteController;
use Modules\Suivi\Http\Controllers\SpectrePisteController;
use Modules\Suivi\Http\Controllers\SpectreTiersController;
use Modules\Suivi\Http\Controllers\TableauDeBordController;
use Modules\Suivi\Http\Controllers\TexteTypeController;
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

    // --- Mission dev-backend (ecran 95 « Modele de devis ») — point de
    // livraison signe du logo de la filiale, Modules\Suivi\Http\Resources\
    // ModeleDevisResource.logo_url. MEME PATRON EXACT QUE 'devis.bon-accord'
    // et 'devis.pdf' juste au-dessus : 'auth:sanctum' PUIS 'signed', les
    // DEUX (SEC-L4-01) — Auth::user() ne doit jamais valoir null sur ce
    // chemin, sans quoi FilialePolicy::view (appelee explicitement dans
    // Modules\Suivi\Http\Controllers\ModeleDevisController::livrerLogo())
    // ne pourrait jamais s'executer. VIT DANS suivi (et non core comme
    // devis.pdf) : le logo n'a pas d'equivalent dans core, et cette route
    // n'est de toute facon PAS sous 'module:suivi' — un logo de filiale
    // reste consultable meme en installation Pilocom seul si la filiale a
    // malgre tout une ligne suivi_modele_devis (cas marginal, mais 404 par
    // Global Scope si suivi n'est jamais arrive a y ecrire quoi que ce
    // soit).
    Route::get('/filiales/{filiale}/modele-devis/logo', [ModeleDevisController::class, 'livrerLogo'])
        ->name('modele-devis.logo')
        ->middleware(['auth:sanctum', 'signed']);

    // --- Decision utilisateur directe du 22/10/2026 (docs/decisions.md) —
    // point de livraison signe du logo DE LA FILIALE ELLE-MEME (distinct de
    // 'modele-devis.logo' ci-dessus, qui est le logo de l'en-tete PDF d'un
    // devis : deux colonnes differentes, core_filiale.logo_path vs
    // suivi_modele_devis.logo_path). MEME PATRON EXACT QUE 'devis.bon-accord'
    // / 'devis.pdf' / 'modele-devis.logo' : 'auth:sanctum' PUIS 'signed', les
    // DEUX (SEC-L4-01) — Auth::user() ne doit jamais valoir null sur ce
    // chemin, sans quoi FilialePolicy::view (appelee explicitement dans
    // Modules\Core\Http\Controllers\FilialeController::livrerLogo()) ne
    // pourrait jamais s'executer. VIT DANS core (Filiale est un concept
    // core) et HORS de tout middleware 'module:' : reste accessible meme en
    // installation Pilocom seule.
    Route::get('/filiales/{id}/logo', [FilialeController::class, 'livrerLogo'])
        ->name('filiales.logo')
        ->middleware(['auth:sanctum', 'signed']);

    // --- Audit du 2026-12-07 (audit admin_groupe) — point de livraison
    // signe du logo DU GROUPE (core_groupe.logo_path, distinct de
    // 'filiales.logo' ci-dessus). MEME PATRON EXACT : 'auth:sanctum' PUIS
    // 'signed', les DEUX (SEC-L4-01). Pas de {id} : une seule ligne
    // core_groupe par installation, resolue par GroupeController sans
    // parametre d'URL.
    Route::get('/groupe/logo', [GroupeController::class, 'livrerLogo'])
        ->name('groupe.logo')
        ->middleware(['auth:sanctum', 'signed']);

    // --- SPEC-DEVIS-2026-0001 (2026-10-09) — point de livraison signe du
    // cachet numerise de la filiale, Modules\Suivi\Http\Resources\
    // ModeleDevisResource.cachet_url. MEME PATRON EXACT QUE
    // 'modele-devis.logo' juste au-dessus, meme raisonnement SEC-L4-01 :
    // 'auth:sanctum' PUIS 'signed', les DEUX — Auth::user() ne doit jamais
    // valoir null sur ce chemin, sans quoi FilialePolicy::view (appelee
    // explicitement dans Modules\Suivi\Http\Controllers\
    // ModeleDevisController::livrerCachet()) ne pourrait jamais s'executer.
    // VIT DANS suivi (et non core), PAS SOUS 'module:suivi' — meme motif
    // que le logo : un cachet de filiale reste consultable meme en
    // installation Pilocom seul si la filiale a malgre tout une ligne
    // suivi_modele_devis.
    Route::get('/filiales/{filiale}/modele-devis/cachet', [ModeleDevisController::class, 'livrerCachet'])
        ->name('modele-devis.cachet')
        ->middleware(['auth:sanctum', 'signed']);

    // Decision LLM Council D1 (16/11/2026) — point de livraison signe d'un
    // document de piste (meme patron que devis.pdf / devis.bon-accord :
    // auth:sanctum + signed, disque prive hors webroot ET-09).
    Route::get('/suivi/documents/{id}/telecharger', [DocumentPisteController::class, 'telecharger'])
        ->whereNumber('id')
        ->name('suivi.documents.telecharger')
        ->middleware(['auth:sanctum', 'signed']);

    Route::middleware(['auth:sanctum', 'contexte.filiale'])->group(function (): void {
        Route::post('/auth/deconnexion', [AuthController::class, 'deconnexion']);
        Route::put('/auth/mot-de-passe', [AuthController::class, 'changerMotDePasse']);

        // --- Profil ---
        Route::get('/moi', [ProfilController::class, 'moi']);
        Route::put('/moi', [ProfilController::class, 'mettreAJour']);

        // --- Audit du 2026-12-07 (audit admin_groupe) — GET/PATCH /groupe,
        // POST /groupe/logo. GroupePolicy existait deja (ARCHI-L1) mais
        // n'etait reliee a AUCUNE route : l'ecran « Parametres > Groupe »
        // simulait entierement sa sauvegarde cote frontend. ---
        Route::get('/groupe', [GroupeController::class, 'show']);
        Route::patch('/groupe', [GroupeController::class, 'update']);
        Route::post('/groupe/logo', [GroupeController::class, 'televerserLogo']);

        // --- Organisation : filiales ---
        Route::get('/filiales', [FilialeController::class, 'index']);
        Route::post('/filiales', [FilialeController::class, 'store']);
        Route::post('/filiales/onboarding', [FilialeController::class, 'onboarding']);
        // AVANT /filiales/{id} eut suffi (aucune route GET /filiales/{id} au
        // singulier n'existe dans ce contrat, seul PATCH en porte un) : place
        // ici par lisibilite, juste apres les routes de liste/creation.
        // Mission dev-backend (ecran admin_groupe /filiales-groupe,
        // 15/10/2026, docs/decisions.md) — bandeau groupe (connexions/echecs
        // 30 jours, comptes verrouilles), RESERVE A admin_groupe
        // (FilialePolicy::voirIndicateursGroupe).
        Route::get('/filiales/indicateurs-groupe', [FilialeController::class, 'indicateursGroupe']);
        Route::patch('/filiales/{id}', [FilialeController::class, 'update']);
        // Decision utilisateur directe du 22/10/2026 (docs/decisions.md) —
        // televersement du logo DE LA FILIALE ELLE-MEME (core_filiale.
        // logo_path, colonne dormante depuis la migration d'origine, jamais
        // reliee a une route jusqu'ici). FilialePolicy::update REUTILISEE
        // DIRECTEMENT (admin_groupe seul). Le point de LIVRAISON
        // ('filiales.logo') vit plus haut, hors de ce groupe, meme raison
        // que modele-devis.logo/devis.pdf/devis.bon-accord : une URL signee
        // n'a pas besoin de contexte.filiale, seulement de auth:sanctum +
        // signed.
        Route::post('/filiales/{id}/logo', [FilialeController::class, 'televerserLogo']);

        // --- Modules ---
        Route::get('/filiales/{id}/modules', [ModuleFilialeController::class, 'index']);
        Route::put('/filiales/{id}/modules', [ModuleFilialeController::class, 'update']);

        // --- Parametrage : parametre_filiale (ecran s34, hors contrat API-L1
        // d'origine, ajoute sous autorisation explicite dev-frontend -- voir
        // ParametreFilialeController). Ecriture ajoutee le 2026-10-01 pour le
        // role administrateur_filiale (FilialePolicy::gererParametres),
        // supprime le 14/10/2026 : la capacite est desormais portee par
        // dg_filiale, meme methode. ---
        Route::get('/filiales/{id}/parametres', [ParametreFilialeController::class, 'index']);
        Route::patch('/filiales/{id}/parametres', [ParametreFilialeController::class, 'update']);

        // --- Mission dev-backend (ecran 95 « Modele de devis ») : upsert
        // implicite en lecture (meme esprit que parametre_filiale), un seul
        // modele par filiale (suivi_modele_devis.filiale_id UNIQUE).
        // Autorisation : FilialePolicy::view / gererParametres, REUTILISEE
        // DIRECTEMENT (pas de nouvelle Policy, voir ModeleDevisController).
        // Le point de LIVRAISON du logo (GET signe, route 'modele-devis.logo')
        // vit plus haut, hors de ce groupe, meme raison que devis.pdf/
        // devis.bon-accord : une URL signee n'a pas besoin de
        // contexte.filiale, seulement de auth:sanctum + signed. ---
        Route::get('/filiales/{id}/modele-devis', [ModeleDevisController::class, 'show']);
        Route::patch('/filiales/{id}/modele-devis', [ModeleDevisController::class, 'update']);
        Route::post('/filiales/{id}/modele-devis/logo', [ModeleDevisController::class, 'televerserLogo']);
        // SPEC-DEVIS-2026-0001 — meme patron exact que la ligne logo ci-dessus.
        Route::post('/filiales/{id}/modele-devis/cachet', [ModeleDevisController::class, 'televerserCachet']);

        // --- Journal d'audit (ecran s35, hors contrat API-L1 d'origine,
        // ajoute le 2026-10-01 : « le journal audit est pour les admins » —
        // voir JournalAuditPolicy / JournalAuditController pour le perimetre
        // exact (admin_groupe, dg_filiale uniquement -- administrateur_
        // filiale, qui portait ce droit jusqu'au 13/10/2026, est supprime
        // le 14/10/2026). ---
        Route::get('/journal-audit', [JournalAuditController::class, 'index']);

        // --- Organisation : equipes ---
        Route::get('/equipes', [EquipeController::class, 'index']);
        Route::post('/equipes', [EquipeController::class, 'store']);
        Route::patch('/equipes/{id}', [EquipeController::class, 'update']);

        // --- Utilisateurs ---
        Route::get('/utilisateurs', [UtilisateurController::class, 'index']);
        Route::post('/utilisateurs', [UtilisateurController::class, 'store']);
        // Mission dev-backend (ecran admin_groupe /utilisateurs, 15/10/2026,
        // docs/decisions.md) — bandeau groupe (pourcentage de double
        // authentification parmi les roles sensibles, commerciaux sans
        // double authentification, comptes verrouilles), RESERVE A
        // admin_groupe (UtilisateurPolicy::voirIndicateursGroupe). AUCUN
        // GET /utilisateurs/{id} au singulier n'existe dans ce contrat :
        // aucune ambiguite de routage avec les segments {id}/... ci-dessous.
        Route::get('/utilisateurs/indicateurs-groupe', [UtilisateurController::class, 'indicateursGroupe']);
        Route::get('/utilisateurs/{id}', [UtilisateurController::class, 'show'])->whereNumber('id');
        Route::patch('/utilisateurs/{id}', [UtilisateurController::class, 'update']);
        Route::post('/utilisateurs/{id}/desactiver', [UtilisateurController::class, 'desactiver']);
        // Miroir de desactiver() ci-dessus, ajoute le 2026-12-05 (decision
        // utilisateur) : jusqu'ici aucune route ne permettait de reactiver
        // un compte desactive, pour aucun role.
        Route::post('/utilisateurs/{id}/reactiver', [UtilisateurController::class, 'reactiver']);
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
        // AVANT /tiers/{id} (sans contrainte numerique sur {id} ici) :
        // sinon "valeurs-filtres" serait capture comme {id} par le premier
        // chemin enregistre, l'ordre de declaration faisant foi pour Laravel.
        Route::get('/tiers/valeurs-filtres', [TiersController::class, 'valeursFiltres']);
        Route::get('/tiers/{id}', [TiersController::class, 'show']);
        Route::patch('/tiers/{id}', [TiersController::class, 'update']);
        Route::post('/tiers/{id}/archiver', [TiersController::class, 'archiver']);
        Route::post('/tiers/{id}/convertir', [TiersController::class, 'convertir']);
        Route::post('/tiers/{id}/conversion/valider', [TiersController::class, 'validerConversion']);

        // --- Onglet « Historique » de la fiche tiers (ecran 26), AJOUTE le
        // 08/10/2026 (API-L2.json operationId=listerJournalAuditTiers).
        // INDEPENDANTE de /journal-audit ci-dessus : AUCUN RECOURS a
        // JournalAuditPolicy::viewAny (non reouverte, non elargie). Securite
        // propre a cette route : TiersPolicy::view sur le tiers du chemin
        // (JournalAuditController::pourTiers), filtrage SERVEUR strict sur
        // objet_type='tiers' ET objet_id={id} — voir le docblock du
        // controleur pour le detail complet de ce qui rend l'ouverture sure.
        Route::get('/tiers/{id}/journal-audit', [JournalAuditController::class, 'pourTiers']);

        // --- Lot L2 : Contacts ---
        Route::get('/contacts', [ContactController::class, 'indexGlobal']);
        Route::get('/contacts/{id}', [ContactController::class, 'show'])->whereNumber('id');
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
        Route::get('/pistes/{id}/co-commerciaux-candidats', [PisteController::class, 'candidatsCoCommercial']);

        // --- Lot L2 : Activites (RG-10, RG-22, CA-34, CA-40) ---
        Route::get('/activites', [ActiviteController::class, 'index']);
        Route::post('/activites', [ActiviteController::class, 'store']);
        // Ajout du 2026-12-02 (audit activite-detail) — AUCUNE lecture
        // unitaire n'existait : la fiche detail du front recuperait une
        // page de 100 activites et cherchait la sienne dedans, invisible
        // au-dela. ActivitePolicy::view() existait deja (utilisee par
        // Activite::visiblesPar() comme reference de semantique, jamais
        // appelee elle-meme) : aucune Policy nouvelle.
        Route::get('/activites/{id}', [ActiviteController::class, 'show']);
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
    // Mission BACKEND-suivi (ecart maquette 42 second tableau « Comptes non
    // travailles », 12/10/2026) — API-L3.json ajout ADDITIF, voir le
    // docblock de ChargePortefeuilleController::comptesNonTravailles().
    Route::get('/portefeuilles/comptes-non-travailles', [ChargePortefeuilleController::class, 'comptesNonTravailles']);

    Route::get('/demandes-attribution', [DemandeAttributionController::class, 'index']);
    Route::post('/demandes-attribution', [DemandeAttributionController::class, 'store']);
    Route::post('/demandes-attribution/{id}/decision', [DemandeAttributionController::class, 'decision']);

    Route::get('/tiers/{id}/spectre', [SpectreTiersController::class, 'show']);
    Route::put('/tiers/{id}/spectre', [SpectreTiersController::class, 'remplacer']);

    Route::get('/pistes/{id}/spectre', [SpectrePisteController::class, 'show']);
    Route::put('/pistes/{id}/spectre', [SpectrePisteController::class, 'remplacer']);
    Route::get('/pistes/{id}/couverture', [CouvertureController::class, 'show']);

    // Mission dev-backend (ecran 22 « Synthese » de la fiche tiers, bloc
    // « Environnement actuel », demande validee par l'utilisateur le
    // 2026-10-07) — API-L3.json tag Environnement. suivi_solution_existante
    // etait deja migree (AMB-L3-02) mais n'avait aucune route : LECTURE
    // publiee en premier. Meme regime d'autorisation que /tiers/{id}/spectre :
    // SolutionExistantePolicy::view, calquee sur SpectrePolicy (detention du
    // compte OU piste active chez ce tiers).
    Route::get('/tiers/{id}/environnement', [SolutionExistanteController::class, 'index']);
    // CREATION ajoutee le meme jour (bouton « Ajouter une solution » du
    // frontend) : double garde SolutionExistantePolicy::view (tiers) +
    // SolutionExistantePolicy::create (role), voir le docblock du
    // controleur. Aucun PATCH/DELETE : mission ulterieure separee.
    Route::post('/tiers/{id}/environnement', [SolutionExistanteController::class, 'store']);

    // Decisions LLM Council D1, D2, D3 (16/11/2026) — GED Piste & Tiers,
    // Qualification financiere Tiers et Planning hebdomadaire unifie.
    Route::get('/pistes/{id}/documents', [DocumentPisteController::class, 'indexParPiste'])->whereNumber('id');
    Route::post('/pistes/{id}/documents', [DocumentPisteController::class, 'store'])->whereNumber('id');
    Route::get('/tiers/{id}/documents', [DocumentPisteController::class, 'indexParTiers'])->whereNumber('id');
    Route::post('/documents/{id}/archiver', [DocumentPisteController::class, 'archiver'])->whereNumber('id');

    Route::get('/tiers/{id}/qualification', [QualificationTiersController::class, 'show'])->whereNumber('id');
    Route::put('/tiers/{id}/qualification', [QualificationTiersController::class, 'update'])->whereNumber('id');

    Route::get('/planning/semaine', [PlanningController::class, 'semaine']);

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

    // --- Mission dev-backend (ecran 96 « Textes types ») — CRUD complet de
    // suivi_texte_type. SUPPRESSION PHYSIQUE AUTORISEE (DELETE), a la
    // difference du reste de ce groupe (RG-22 ne vise pas un texte
    // d'edition reutilisable) : voir Modules\Suivi\Http\Controllers\
    // TexteTypeController.
    //
    // PLACEMENT : la mission demandait « le meme bloc que les autres
    // /referentiels/* » (le groupe core, lignes 184-207 plus haut, SANS
    // middleware module:). DIVERGENCE ASSUMEE ET SIGNALEE : suivi_texte_type
    // est une table du schema suivi (RG-22 § modele_donnees), et ce groupe
    // est deja SOUS 'module:suivi' (404, jamais 403, en installation
    // Pilocom seul) — l'inscrire plutot dans le groupe core ungated
    // l'exposerait a une filiale qui n'a jamais achete le CRM Groupe. Le
    // prefixe /referentiels/textes-types est conserve pour la coherence du
    // nommage cote frontend ; seul le GROUPE de montage differe.
    Route::get('/referentiels/textes-types', [TexteTypeController::class, 'index']);
    Route::post('/referentiels/textes-types', [TexteTypeController::class, 'store']);
    Route::patch('/referentiels/textes-types/{id}', [TexteTypeController::class, 'update'])->whereNumber('id');
    Route::delete('/referentiels/textes-types/{id}', [TexteTypeController::class, 'destroy'])->whereNumber('id');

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

    // AJOUT (ecart A, ecran 83) — API-L4 chemin additif : l'historique
    // complet du circuit (toutes les lignes, tous cycles) rejouable A TOUT
    // MOMENT, pas seulement dans la reponse immediate de soumettre()/
    // decider(). Autorisation : DevisPolicy::view (meme droit que GET
    // /devis/{id}, PAS ValidationDevisPolicy::viewAny qui restreint a ce
    // que l'appelant peut DECIDER — trop etroit pour une simple lecture
    // d'historique).
    Route::get('/devis/{id}/validations', [ValidationDevisController::class, 'historique'])->whereNumber('id');

    // Lot L4d-2 (mission BACKEND-L4d-2) — generation du PDF du devis.
    // API-L4 fait foi (tag Document, ET-09, ET-12, RG-32, ADR-L4-02,
    // ADR-L4-06, ADR-L4-07). SOUS module:suivi : generer un PDF est une
    // capacite du CRM, a la difference de la LIVRAISON du fichier deja
    // genere (GET /api/v1/devis/{id}/pdf, nommee 'devis.pdf'), qui vit dans
    // core et hors de ce groupe (voir plus haut, x-livraison-pdf).
    Route::post('/devis/{id}/pdf', [PdfDevisController::class, 'generer'])->whereNumber('id');

    // Lot L7d (mission L7d) — API-L7.json fait foi. Tableaux de bord de
    // suivi (EF-12.1, EF-12.2). MEME GROUPE que le reste du module suivi :
    // module:suivi EN PREMIER (404 en installation « Pilocom seul », jamais
    // 403), contexte.filiale ENSUITE. GET /indicateurs (EF-12.4) ET GET
    // /indicateurs/evolution-mensuelle EN SONT SORTIES (BUG-L7-04,
    // docs/decisions.md, 22/10/2026) : voir leur propre groupe dedie
    // 'module.repli_perimetre:suivi' plus bas.
    Route::get('/tableaux-de-bord/commercial', [TableauDeBordController::class, 'commercial']);
    // ADDENDUM (mission BI commercial, 14/10/2026, decision utilisateur
    // explicite) — API-L7.json fait foi. MEME GROUPE, MEME MIDDLEWARE que la
    // route juste au-dessus (module:suivi EN PREMIER, contexte.filiale
    // ENSUITE) : frequence d'activites jour par jour, pour alimenter un
    // diagramme frontend.
    Route::get('/tableaux-de-bord/commercial/frequence-activites', [TableauDeBordController::class, 'frequenceActivites']);
    // ADDENDUM (mission BI commercial, 14/10/2026, decision utilisateur
    // explicite — capture d'ecran precise a reproduire, PAS une maquette
    // generique) — API-L7.json fait foi. MEME GROUPE, MEME MIDDLEWARE que
    // les deux routes juste au-dessus (module:suivi EN PREMIER, contexte.
    // filiale ENSUITE) : fiche commerciale complete d'UN commercial.
    Route::get('/tableaux-de-bord/commercial/fiche', [TableauDeBordController::class, 'fiche']);
    Route::get('/tableaux-de-bord/equipe', [TableauDeBordController::class, 'equipe']);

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
| Correctif audit-UX F-12 — GET/POST /suivi/pistes/{id}/commentaires-
| supervision, GROUPE DEDIE
|--------------------------------------------------------------------------
|
| SORTIES du groupe 'module:suivi' ci-dessus (ou elles vivaient depuis leur
| ajout initial) : un dirigeant_groupe (compte multi-filiale, filiale_id
| NULL) sans X-Filiale-Id etait rejete en 404 par Modules\Core\Http\
| Middleware\ModuleActif AVANT MEME D'ATTEINDRE CommentaireSupervisionPolicy
| (qui, elle, autorise deja correctement ce role via superviseFiliale()) —
| CU-55 lui est donc inatteignable alors que son compte et ses droits sont
| corrects (confirme empiriquement : le MEME appel avec X-Filiale-Id force
| passe le controle de module).
|
| 'module.piste_ciblee:suivi' (Modules\Core\Http\Middleware\
| ModuleActifSurPisteCiblee), PAS 'module.repli_perimetre:suivi' : cette
| route cible UNE piste precise deja identifiee par {id}, jamais un
| agregat perimetre-entier — repondre a « le module est-il actif » exige de
| consulter la filiale DE CETTE PISTE, ni celle (souvent NULL) de
| l'appelant, ni un repli sur l'ensemble de son perimetre de supervision.
| NE REMPLACE NI NE MODIFIE 'module' NI 'module.repli_perimetre' : CES DEUX
| ROUTES SONT LES SEULES DE CE GROUPE (CTRL = 2, meme discipline que
| Modules\Core\Http\Middleware\ModuleActifSurLePerimetre et BUG-L7-04).
*/
Route::prefix('v1/suivi')->middleware(['auth:sanctum', 'module.piste_ciblee:suivi', 'contexte.filiale'])->group(function (): void {
    Route::get('/pistes/{id}/commentaires-supervision', [CommentaireSupervisionController::class, 'index'])->whereNumber('id');
    Route::post('/pistes/{id}/commentaires-supervision', [CommentaireSupervisionController::class, 'store'])->whereNumber('id');
});

/*
|--------------------------------------------------------------------------
| BUG-L7-04 (docs/decisions.md, 22/10/2026) — GET /suivi/indicateurs et GET
| /suivi/indicateurs/evolution-mensuelle, GROUPE DEDIE
|--------------------------------------------------------------------------
|
| SORTIES du groupe 'module:suivi' ci-dessus (ou elles vivaient depuis L7d) :
| un dirigeant_groupe pur (compte multi-filiale, filiale_id NULL) sans
| X-Filiale-Id etait rejete en 404 par Modules\Core\Http\Middleware\
| ModuleActif AVANT MEME D'ATTEINDRE le controleur, alors que
| Modules\Suivi\Http\Controllers\TableauDeBordController::indicateurs()/
| evolutionMensuelle() savent DEJA agreger sur tout le perimetre
| (Utilisateur::perimetreCommercial()) quand aucune filiale n'est demandee —
| la vue par defaut « Toutes les filiales » du frontend etait donc
| inatteignable pour ce role, meme avec ?filiale_id[] explicite en requete
| (le blocage se produit AVANT la validation de la requete).
|
| 'module.repli_perimetre:suivi' (Modules\Core\Http\Middleware\
| ModuleActifAvecRepliSurPerimetre) EN PREMIER, comme tout middleware
| 'module' : filiale UNIQUE resolue (X-Filiale-Id ou filiale_id propre d'un
| role mono-filiale) -> MEME controle que ModuleActif, comportement
| INCHANGE ; AUCUNE filiale resolue -> repli sur perimetreDeSupervision(),
| passage si le module est actif sur AU MOINS UNE de ses filiales. 404 dans
| les deux cas d'echec, JAMAIS 403 (meme doctrine que ModuleActif).
| NE REMPLACE NI NE MODIFIE 'module' NI 'module.consolide' : CES DEUX
| ROUTES SONT LES SEULES DE CE GROUPE (CTRL = 2, meme discipline que
| Modules\Core\Http\Middleware\ModuleActifSurLePerimetre). Les quatre autres
| routes du tag « Tableaux de bord suivi » (commercial, commercial/
| frequence-activites, commercial/fiche, equipe) restent SOUS 'module:suivi'
| ci-dessus, INCHANGEES : routes a sujet unique, un repli perimetre-entier
| n'aurait aucun sens semantique sur elles.
|
| API-L7.json N'EST PAS MODIFIE : la reponse HTTP attendue (200, agregation
| perimetre-entier quand aucune filiale n'est demandee) etait DEJA celle
| documentee par le contrat — seul le gate middleware interne empechait de
| l'atteindre, aucune rupture ni ajout de signature publique.
*/
Route::prefix('v1/suivi')->middleware(['auth:sanctum', 'module.repli_perimetre:suivi', 'contexte.filiale'])->group(function (): void {
    Route::get('/indicateurs', [TableauDeBordController::class, 'indicateurs']);
    // ADDENDUM (mission BACKEND-suivi, Ecart 1 « Devis emis et acceptes par
    // mois », 12/10/2026) — API-L7.json fait foi. AVANT /indicateurs n'aurait
    // aucune incidence (segments distincts), place APRES par lisibilite
    // (meme racine de chemin).
    Route::get('/indicateurs/evolution-mensuelle', [TableauDeBordController::class, 'evolutionMensuelle']);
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
    Route::post('/lignes-offre', [LigneOffreController::class, 'store']);
    Route::patch('/lignes-offre/{id}', [LigneOffreController::class, 'update'])->whereNumber('id');

    Route::post('/baremes/entree', [BaremeEntreeController::class, 'store']);
    Route::post('/baremes/scoring', [GrilleScoringController::class, 'store']);
    Route::post('/baremes/{id}/activer', [BaremeController::class, 'activer'])->whereNumber('id');

    Route::post('/pistes/{id}/entree', [EntreePipelineController::class, 'store'])->whereNumber('id');
    Route::patch('/pistes/{id}/entree', [EntreePipelineController::class, 'update'])->whereNumber('id');
    Route::patch('/pistes/{id}/entree/base', [EntreePipelineController::class, 'corrigerBase'])->whereNumber('id');

    Route::post('/pistes/{id}/evaluations', [EvaluationController::class, 'store'])->whereNumber('id');
});

/*
|--------------------------------------------------------------------------
| Correctif audit-pilocom F-P01 — lecture perimetre du lot L5, GROUPE DEDIE
|--------------------------------------------------------------------------
|
| SORTIES du groupe 'module:pilotage' ci-dessus : memes raisons EXACTES que
| BUG-L7-04 (deja corrige pour 2 routes du module suivi) — un dirigeant_groupe
| (compte groupe, filiale_id NULL) sans X-Filiale-Id etait rejete en 404 par
| Modules\Core\Http\Middleware\ModuleActif AVANT MEME d'atteindre le
| controleur, alors que Policy et Global Scope (perimetreCommercial(), EGAL a
| perimetreDeSupervision() pour ce role) l'autorisent deja correctement —
| cf la table des acteurs du cahier des charges Pilocom, § 9 (L sur Lignes
| d'offre, Bareme d'entree, Entree au pipeline, Probabilite de base,
| Evaluations de score).
|
| 'module.repli_perimetre:pilotage' (Modules\Core\Http\Middleware\
| ModuleActifAvecRepliSurPerimetre, DEJA utilise pour 'suivi', jamais
| modifie ici, seulement reutilise avec un module different) : filiale
| UNIQUE resolue (X-Filiale-Id ou filiale_id propre d'un role mono-filiale)
| -> comportement INCHANGE ; aucune filiale resolue -> repli sur
| perimetreDeSupervision(), passage si le module est actif sur AU MOINS UNE
| de ses filiales. 404 dans les deux cas d'echec, JAMAIS 403.
|
| Routes d'ECRITURE (POST/PATCH) RESTENT dans le groupe 'module:pilotage'
| ci-dessus, INCHANGEES : un repli perimetre-entier n'a aucun sens pour une
| ecriture, qui vise toujours UNE filiale precise (et reste de toute facon
| fermee a dirigeant_groupe par la Policy, pas par ce middleware).
|
| PIEGE DE ROUTAGE CONSERVE : /pistes/en-attente-entree AVANT
| /pistes/{id}/evaluations|probabilite (declares dans le groupe suivant) —
| ->whereNumber('id') sur les routes a parametre rend cet ordre indifferent.
*/
Route::prefix('v1/pilotage')->middleware(['auth:sanctum', 'module.repli_perimetre:pilotage', 'contexte.filiale'])->group(function (): void {
    Route::get('/lignes-offre', [LigneOffreController::class, 'index']);
    Route::get('/baremes', [BaremeController::class, 'index']);
    Route::get('/pistes/en-attente-entree', [PisteEnAttenteEntreeController::class, 'index']);
    Route::get('/pistes/{id}/evaluations', [EvaluationController::class, 'index'])->whereNumber('id');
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
| toute Policy). AUCUNE ROUTE DELETE (RG-P20). ECART-L6-01 (route de
| MODIFICATION) FERME le 25/10/2026 (decision utilisateur) : PATCH
| /pilotage/hypotheses/{id} delegue a AgregatJeuHypotheses::modifier(), deja
| ecrit et deja garde par JeuHypothesesPolicy::update(), simplement jamais
| relie avant cette date. ECART-L6-02 (route de REVISION d'un jeu ACTIF)
| FERMEE le 26/10/2026 (decision utilisateur) : POST
| /pilotage/hypotheses/{id}/reviser delegue a RevisionJeuHypotheses::reviser(),
| deja ecrit et deja teste, simplement jamais relie non plus avant cette
| date.
|
| PIEGE DE ROUTAGE EVITE : /pilotage/cascade (GET) et /pilotage/cascade/simuler
| (POST) partagent un prefixe mais pas de {id} — aucune ambiguite de
| resolution, les deux verbes HTTP et les deux segments distincts suffisent.
*/
Route::prefix('v1/pilotage')->middleware(['auth:sanctum', 'module:pilotage', 'contexte.filiale'])->group(function (): void {
    Route::post('/hypotheses', [HypothesesController::class, 'store']);
    Route::patch('/hypotheses/{id}', [HypothesesController::class, 'modifier'])->whereNumber('id');
    Route::post('/hypotheses/{id}/soumettre', [HypothesesController::class, 'soumettre'])->whereNumber('id');
    Route::post('/hypotheses/{id}/valider', [HypothesesController::class, 'valider'])->whereNumber('id');
    Route::post('/hypotheses/{id}/reviser', [HypothesesController::class, 'reviser'])->whereNumber('id');

    Route::post('/cascade/simuler', [CascadeController::class, 'simuler']);
});

/*
|--------------------------------------------------------------------------
| Correctif audit-pilocom F-P01 — lecture perimetre du lot L6, GROUPE DEDIE
|--------------------------------------------------------------------------
|
| MEME correctif, MEME raison et MEME middleware reutilise que le groupe de
| lecture L5 juste au-dessus : 'module.repli_perimetre:pilotage' remplace
| 'module:pilotage' pour TOUTE route de lecture perimetre du lot L6
| (hypotheses, cascade, suivi-periode, tableaux de bord, evolution
| mensuelle, exports). Les routes d'ECRITURE (POST/PATCH ci-dessus) restent
| INCHANGEES sous 'module:pilotage'.
*/
Route::prefix('v1/pilotage')->middleware(['auth:sanctum', 'module.repli_perimetre:pilotage', 'contexte.filiale'])->group(function (): void {
    Route::get('/hypotheses', [HypothesesController::class, 'index']);
    Route::get('/hypotheses/{id}/observe', [HypothesesController::class, 'observer'])->whereNumber('id');

    Route::get('/cascade', [CascadeController::class, 'show']);

    Route::get('/suivi-periode', [SuiviPeriodeController::class, 'show']);

    // Lot L7d (mission L7d) — API-L7.json fait foi. Tableaux de bord de
    // pilotage (EF-P8.1 a EF-P8.3) et evolution mensuelle (EF-P8.5).
    Route::get('/tableaux-de-bord/commercial', [PilotageTableauDeBordController::class, 'commercial']);
    Route::get('/tableaux-de-bord/responsable', [PilotageTableauDeBordController::class, 'responsable']);
    Route::get('/tableaux-de-bord/direction', [PilotageTableauDeBordController::class, 'direction']);
    // Ajoute le 2026-10-05 (ecran « Synthese PDF », decision utilisateur) —
    // meme Policy, meme jeu, memes filtres que la route JSON ci-dessus, voir
    // Modules\Pilotage\Services\SynthesePdf.
    Route::get('/tableaux-de-bord/direction/pdf', [PilotageTableauDeBordController::class, 'directionPdf']);
    Route::get('/evolution-mensuelle', [PilotageTableauDeBordController::class, 'evolutionMensuelle']);

    // Lot L7e (mission L7e) — x-exports « pilotage » d'API-L7.json
    // (EF-P8.6, ADR-L7-04, ARB-L7-07). TROIS ROUTES EXPLICITES.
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
| DEUX groupes DEDIES, portant le middleware NOUVEAU
| 'module.consolide:<module>' (Modules\Core\Http\Middleware\
| ModuleActifSurLePerimetre) EN PREMIER — jamais 'module:<module>'. Les
| middlewares 'module' et 'contexte.filiale' des groupes ci-dessus restent
| INCHANGES AU BIT PRES (CTRL-L7-A). AUCUNE autre route ne rejoint ces deux
| groupes, ni en L7 ni apres, sans un nouvel addendum.
|
| ADDENDUM (mission BI dirigeant_groupe, 13/10/2026, decision utilisateur
| explicite) — CTRL-L7-B2 PASSE DE 2 A 3 : /tableaux-de-bord/
| classement-commerciaux (API-L7 operationId=classementCommerciauxSuivi)
| REJOINT LE GROUPE v1/suivi CI-DESSOUS, MEME MIDDLEWARE, MEME POLICY
| (voirGroupe) QUE /groupe — classement des commerciaux de TOUT le
| perimetre de supervision, AUCUN ?filiale_id ici. CTRL-L7-B3 (groupe
| pilotage) RESTE A 1, INCHANGE.
|
| X-Filiale-Id RETRECIT la consolidation sur ces routes (regle renversee
| par ADR-L7-11) : le client qui veut le groupe ne l'envoie pas.
*/
Route::prefix('v1/suivi')->middleware(['auth:sanctum', 'module.consolide:suivi', 'contexte.filiale'])->group(function (): void {
    Route::get('/tableaux-de-bord/groupe', [TableauDeBordController::class, 'groupe']);
    Route::get('/tableaux-de-bord/classement-commerciaux', [TableauDeBordController::class, 'classementCommerciaux']);
});

Route::prefix('v1/pilotage')->middleware(['auth:sanctum', 'module.consolide:pilotage', 'contexte.filiale'])->group(function (): void {
    Route::get('/previsions/groupe', [PrevisionsController::class, 'groupe']);
});
