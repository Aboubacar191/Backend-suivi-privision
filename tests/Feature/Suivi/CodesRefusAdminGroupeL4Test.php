<?php

namespace Tests\Feature\Suivi;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Modules\Core\Models\CategorieSolution;
use Modules\Core\Models\Devis;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Groupe;
use Modules\Core\Models\ModuleFiliale;
use Modules\Core\Models\ParametreFiliale;
use Modules\Core\Models\Piste;
use Modules\Core\Models\Tiers;
use Modules\Core\Models\Utilisateur;
use Modules\Suivi\Models\Article;
use Modules\Suivi\Models\LigneDevis;
use Modules\Suivi\Models\ValidationDevis;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\CreeLesRoles;
use Tests\TestCase;

/**
 * Mission QA-L4-CODES — MESURE, operation par operation, du code HTTP
 * REELLEMENT rendu a un compte admin_groupe SEUL sur les neuf operations
 * de L4 dont API-L4.json documente une reponse 403.
 *
 * CETTE SUITE NE JUGE RIEN : elle CONSTATE. Chaque test porte, dans son
 * nom et dans son assertion, le code OBSERVE, pas le code espere. Une
 * mesure qui n'est pas rejouable se perime au premier changement de code :
 * c'est la raison d'etre de ce fichier, et non la couverture d'une
 * fonctionnalite (qui vit deja dans CatalogueArticlesHttpTest,
 * LignesDevisHttpTest, ValidationDevisHttpTest, PdfDevisHttpTest et
 * VersionDevisHttpTest).
 *
 * LES TROIS GARDES DE VALIDITE DE LA MESURE, sans lesquels tout 404 mesure
 * ici serait ININTERPRETABLE — les deux premiers sont les deux pieges
 * nommes par la mission, le troisieme sonde le mecanisme lui-meme :
 *
 *  1. test_garde_le_compte_admin_groupe_est_realiste : un admin_groupe
 *     SEUL n'a PAS de filiale (filiale_id NULL, ADR-L1-04) et son
 *     perimetreCommercial() est l'ENSEMBLE VIDE (ARCHI-L1-ADDENDUM,
 *     ADR-L1-11 point 3 : absence d'octroi volontaire). Lui preter une
 *     filiale par accident fausserait la totalite des neuf mesures.
 *
 *  2. test_garde_le_module_suivi_est_actif_et_le_contexte_est_resolu : le
 *     middleware 'module:suivi' rend 404 — jamais 403 — quand le module
 *     est inactif, AVANT contexte.filiale et avant toute Policy
 *     (docs/securite-droits.md § 2). Un 404 de middleware et un 404 de
 *     findOrFail sont INDISTINGUABLES dans la reponse HTTP (API-L4 : « 404
 *     signifie inexistant, hors perimetre, OU module inactif :
 *     indistinctement »). Le garde etablit, par un 200 sur la MEME filiale
 *     et le MEME compte, que le middleware laisse passer : tout 404 mesure
 *     ensuite vient donc d'ailleurs.
 *
 *  3. test_garde_le_global_scope_rend_lensemble_vide_sous_lidentite_admin_groupe :
 *     sous l'identite mesuree, les quatre modeles concernes rendent ZERO
 *     ligne alors que les lignes existent en base (comptage SQL direct).
 *     C'est la premiere moitie de « la recherche echoue avant la Policy »,
 *     mesuree plutot que deduite.
 *
 * MECANISME MESURE (docs/securite-droits.md § 2, ordre des trois filtres) :
 * module actif -> perimetre (Global Scope
 * Modules\Core\Models\Scopes\FiltragePerimetreFiliale) -> role (Policy).
 * suivi.article, suivi.ligne_devis, suivi.validation_devis et core.devis
 * sont de nature COMMERCIALE : leur Global Scope lit perimetreCommercial(),
 * vide pour ce compte, donc whereIn('filiale_id', []) — zero ligne. Sur un
 * chemin portant {id}, le controleur commence par un findOrFail() soumis a
 * ce scope : la RECHERCHE echoue AVANT que la Policy ne soit consultee.
 */
class CodesRefusAdminGroupeL4Test extends TestCase
{
    use CreeLesRoles;
    use RefreshDatabase;

    private Groupe $groupe;

    private Filiale $filiale;

    private Utilisateur $admin;

    private Utilisateur $commercial;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');

        $this->creeLesRoles();

        $this->groupe = Groupe::factory()->create();
        $this->filiale = Filiale::factory()->for($this->groupe)->create();

        // PIEGE PRINCIPAL DE LA MISSION : sans cette ligne, les neuf
        // mesures rendraient 404 pour un motif de MODULE INACTIF, et non
        // pour le motif que l'on cherche a mesurer.
        ModuleFiliale::query()->create([
            'filiale_id' => $this->filiale->getKey(),
            'module' => 'suivi',
            'actif' => true,
        ]);

        ParametreFiliale::query()->create([
            'filiale_id' => $this->filiale->getKey(),
            'cle' => 'seuil_validation_devis_niveau_1',
            'valeur' => '5000000',
            'type' => 'montant',
            'module' => 'suivi',
        ]);

        ParametreFiliale::query()->create([
            'filiale_id' => $this->filiale->getKey(),
            'cle' => 'seuil_validation_devis_niveau_2',
            'valeur' => '20000000',
            'type' => 'montant',
            'module' => 'suivi',
        ]);

        // ADR-L1-04 — compte groupe : filiale_id NULL. compteGroupe() est
        // la SEULE facon correcte de monter ce compte ; un
        // Utilisateur::factory()->create() lui donnerait une filiale.
        $this->admin = Utilisateur::factory()->compteGroupe()->create();
        $this->admin->assignRole('admin_groupe');

        $this->commercial = Utilisateur::factory()->create(['filiale_id' => $this->filiale->getKey()]);
        $this->commercial->assignRole('commercial');
    }

    /**
     * Illuminate\Auth\RequestGuard memoise le PREMIER utilisateur resolu :
     * Auth::forgetGuards() avant chaque appel (convention du depot).
     * X-Filiale-Id est PRATIQUEMENT OBLIGATOIRE pour un role
     * multi-filiale sur /suivi/* (API-L4) : sans lui, ModuleActif ne
     * resout aucune filiale et rend 404 — encore un 404 du mauvais motif.
     */
    private function requeteAdmin(): static
    {
        Auth::forgetGuards();

        return $this
            ->withHeader('Authorization', 'Bearer '.$this->admin->createToken('api')->plainTextToken)
            ->withHeader('X-Filiale-Id', (string) $this->filiale->getKey());
    }

    /**
     * Corps VALIDE au sens des FormRequest. INDISPENSABLE : une
     * FormRequest est validee AVANT que le corps du controleur ne
     * s'execute ; un corps invalide rendrait 422 et masquerait le code que
     * l'on mesure.
     *
     * @return array<string, mixed>
     */
    private function corpsArticleValide(): array
    {
        return [
            'reference' => 'QA-L4-'.uniqid(),
            'designation' => 'Licence annuelle',
            'type' => 'licence',
            'unite' => 'licence',
            'categorie_solution_id' => CategorieSolution::factory()->for($this->filiale, 'filiale')->create()->getKey(),
            'prix_ht' => 1_500_000,
            'taux_tva' => '18.00',
        ];
    }

    private function articleDeLaFiliale(): Article
    {
        return Article::factory()->create(['filiale_id' => $this->filiale->getKey()]);
    }

    private function piste(): Piste
    {
        $tiers = Tiers::factory()->create(['filiale_id' => $this->filiale->getKey()]);

        return Piste::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'tiers_id' => $tiers->getKey(),
            'porteur_id' => $this->commercial->getKey(),
        ]);
    }

    private function devisBrouillonAvecLigne(): Devis
    {
        $devis = Devis::factory()->for($this->piste())->create([
            'filiale_id' => $this->filiale->getKey(),
            'statut' => 'brouillon',
            'numero' => null,
            'created_by' => $this->commercial->getKey(),
            'total_ht' => 100_000,
        ]);

        LigneDevis::factory()->for($devis, 'devis')->create([
            'filiale_id' => $this->filiale->getKey(),
            'prix_unitaire_ht' => 100_000,
            'remise_pct' => '0.00',
            'total_ht' => 100_000,
        ]);

        return $devis;
    }

    /**
     * ADR-L4-05 (trigger trg_ligne_devis_immuable) : la ligne s'insere sur
     * le BROUILLON, le devis bascule ensuite.
     */
    private function devisFigeNumerote(): Devis
    {
        $devis = $this->devisBrouillonAvecLigne();

        $devis->numero = 'ABJ-DEV-2026-0099';
        $devis->statut = 'valide';
        $devis->save();

        return $devis->refresh();
    }

    private function devisEnValidationAvecLigneEnAttente(): Devis
    {
        $devis = $this->devisBrouillonAvecLigne();

        $devis->statut = 'en_validation';
        $devis->save();

        ValidationDevis::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'devis_id' => $devis->getKey(),
            'niveau' => 1,
            'decision' => 'en_attente',
        ]);

        return $devis->refresh();
    }

    /**
     * DISCRIMINANT MESURE, ET NON DEDUIT. Deux sources distinctes
     * produisent un 403 { code: "RG-06" } sur ces routes :
     *   - le middleware 'contexte.filiale', via
     *     Modules\Core\Exceptions\AccesHorsPerimetre, message « Filiale
     *     hors de votre perimetre. » (X-Filiale-Id hors perimetre) ;
     *   - une Policy qui refuse, via AccessDeniedHttpException, message
     *     « Cette action n'est pas autorisee. » (bootstrap/app.php).
     * Le CODE ne les distingue pas, le MESSAGE si. Cette assertion
     * etablit que le 403 mesure vient bien de la POLICY, c'est-a-dire du
     * TROISIEME filtre — donc que les deux premiers ont ete franchis.
     *
     * @param  TestResponse<Response>  $reponse
     */
    private function assertRefusDePolicy(TestResponse $reponse): void
    {
        $reponse->assertJsonPath('code', 'RG-06');
        $reponse->assertJsonPath('message', "Cette action n'est pas autorisee.");
    }

    /**
     * Enveloppe du 404 (bootstrap/app.php, renderer
     * NotFoundHttpException) : { message, code: "RGL1-02" }. Elle est
     * IDENTIQUE que le 404 vienne du middleware 'module:suivi' ou d'un
     * findOrFail — c'est voulu (pas d'oracle de licence). C'est le GARDE 2
     * qui ecarte la premiere cause, pas cette assertion.
     *
     * @param  TestResponse<Response>  $reponse
     */
    private function assertRessourceIntrouvable(TestResponse $reponse): void
    {
        $reponse->assertJsonPath('code', 'RGL1-02');
        $reponse->assertJsonPath('message', 'Ressource introuvable.');
    }

    // =================================================================
    // GARDES DE VALIDITE DE LA MESURE
    // =================================================================

    /**
     * GARDE 1 — le compte mesure est un admin_groupe REALISTE : aucune
     * filiale, perimetre commercial VIDE, mais filialesAutorisees() NON
     * vide (nature Structure : il gere la structure, jamais le contenu
     * commercial — docs/securite-droits.md ligne 118).
     */
    public function test_garde_le_compte_admin_groupe_est_realiste(): void
    {
        $this->assertNull($this->admin->filiale_id, 'Un admin_groupe seul n a pas de filiale (ADR-L1-04).');
        $this->assertSame([], $this->admin->perimetreCommercial(), 'Le perimetre commercial d un admin_groupe seul est l ensemble VIDE.');
        $this->assertContains($this->filiale->getKey(), $this->admin->filialesAutorisees(), 'Un admin_groupe voit toutes les filiales en nature Structure.');
        $this->assertTrue($this->admin->hasRole('admin_groupe'));
        $this->assertSame(['admin_groupe'], $this->admin->getRoleNames()->all(), 'Le compte ne doit porter AUCUN autre role.');
    }

    /**
     * GARDE 2 — LE PIEGE DE LA MISSION. Ce 200 etablit que, pour CE
     * compte et CETTE filiale, le middleware 'module:suivi' et le
     * middleware 'contexte.filiale' laissent tous deux passer. Tout 404
     * mesure dans les tests suivants ne peut donc PAS etre un 404 de
     * module inactif ni d'en-tete de contexte refuse.
     *
     * GET /suivi/articles rend 200 avec une page VIDE : la Policy
     * ArticlePolicy::viewAny autorise, et c'est le Global Scope seul qui
     * vide la page (API-L4, deja prouve par
     * CatalogueArticlesHttpTest::test_get_articles_admin_groupe_seul_obtient_une_page_vide).
     */
    public function test_garde_le_module_suivi_est_actif_et_le_contexte_est_resolu(): void
    {
        $this->articleDeLaFiliale();

        $reponse = $this->requeteAdmin()->getJson('/api/v1/suivi/articles');

        $reponse->assertStatus(200);
        $this->assertSame(0, $reponse->json('meta.total'));
    }

    /**
     * GARDE 3 — SONDE DU MECANISME, et non deduction. Les six 404 mesures
     * plus bas s'expliquent par « la recherche echoue avant la Policy ».
     * Cette sonde MESURE la premiere moitie de cette phrase : sous
     * l'identite de l'admin_groupe (contexte restreint a la filiale, comme
     * le fait le middleware 'contexte.filiale'), le Global Scope rend
     * l'ensemble VIDE sur core.devis, suivi.article, suivi.ligne_devis et
     * suivi.validation_devis — ALORS QUE les lignes existent bel et bien en
     * base (comptage SQL direct, hors Eloquent).
     *
     * Sans elle, on constaterait un 404 sans avoir montre que la recherche
     * est ce qui echoue.
     */
    public function test_garde_le_global_scope_rend_lensemble_vide_sous_lidentite_admin_groupe(): void
    {
        $this->articleDeLaFiliale();
        $this->devisEnValidationAvecLigneEnAttente();

        // Les lignes EXISTENT : comptage SQL direct, hors Global Scope.
        $this->assertGreaterThan(0, DB::table('suivi.article')->count());
        $this->assertGreaterThan(0, DB::table('core.devis')->count());
        $this->assertGreaterThan(0, DB::table('suivi.ligne_devis')->count());
        $this->assertGreaterThan(0, DB::table('suivi.validation_devis')->count());

        Auth::forgetGuards();
        Auth::login($this->admin);
        // Reproduit le retrecissement opere par le middleware
        // 'contexte.filiale' sur X-Filiale-Id (regle 5).
        $this->admin->restreindreFilialesAutoriseesA($this->filiale->getKey());

        $this->assertSame([], $this->admin->perimetreCommercial());
        $this->assertSame(0, Article::query()->count());
        $this->assertSame(0, Devis::query()->count());
        $this->assertSame(0, LigneDevis::query()->count());
        $this->assertSame(0, ValidationDevis::query()->count());

        Auth::logout();
    }

    // =================================================================
    // LES NEUF MESURES
    // =================================================================

    /**
     * MESURE 1/9 — POST /suivi/articles.
     * Aucune recherche prealable : le controleur appelle
     * $this->authorize('create', Article::class) sur la CLASSE. La Policy
     * EST atteinte ('admin_groupe' => false).
     */
    public function test_mesure_post_articles_rend_403(): void
    {
        $reponse = $this->requeteAdmin()->postJson('/api/v1/suivi/articles', $this->corpsArticleValide());

        $reponse->assertStatus(403);
        $this->assertRefusDePolicy($reponse);
    }

    /**
     * MESURE 2/9 — PATCH /suivi/articles/{id}.
     * Modules\Suivi\Http\Controllers\ArticleController::update commence par
     * Article::query()->findOrFail($id), soumis au Global Scope de nature
     * Commerciale : la recherche echoue AVANT l'authorize().
     */
    public function test_mesure_patch_articles_id_rend_404(): void
    {
        $article = $this->articleDeLaFiliale();

        $reponse = $this->requeteAdmin()->patchJson(
            '/api/v1/suivi/articles/'.$article->getKey(),
            ['designation' => 'Designation modifiee']
        );

        $reponse->assertStatus(404);
        $this->assertRessourceIntrouvable($reponse);
    }

    /**
     * MESURE 3/9 — POST /suivi/articles/import.
     * Aucune recherche prealable : authorize('create', Article::class).
     */
    public function test_mesure_post_articles_import_rend_403(): void
    {
        $reponse = $this->requeteAdmin()->postJson('/api/v1/suivi/articles/import', [
            'mode' => 'creation_seule',
            'articles' => [$this->corpsArticleValide()],
        ]);

        $reponse->assertStatus(403);
        $this->assertRefusDePolicy($reponse);
    }

    /**
     * MESURE 4/9 — PUT /suivi/devis/{id}/lignes.
     * LigneDevisController::remplacer charge le devis par findOrFail()
     * avant authorize('update', [LigneDevis::class, $devis]).
     * Pendant deja mesure sur le GET du meme chemin
     * (LignesDevisHttpTest::test_get_lignes_admin_groupe_seul_rend_404).
     */
    public function test_mesure_put_devis_id_lignes_rend_404(): void
    {
        $devis = $this->devisBrouillonAvecLigne();

        $reponse = $this->requeteAdmin()->putJson('/api/v1/suivi/devis/'.$devis->getKey().'/lignes', [
            'lignes' => [
                ['designation' => 'Prestation', 'quantite' => '1.00', 'prix_unitaire_ht' => 100_000, 'taux_tva' => '18.00'],
            ],
        ]);

        $reponse->assertStatus(404);
        $this->assertRessourceIntrouvable($reponse);
    }

    /**
     * MESURE 5/9 — POST /suivi/devis/{id}/soumettre.
     * ValidationDevisController::soumettre charge le devis par findOrFail()
     * avant authorize().
     */
    public function test_mesure_post_devis_id_soumettre_rend_404(): void
    {
        $devis = $this->devisBrouillonAvecLigne();

        $reponse = $this->requeteAdmin()->postJson('/api/v1/suivi/devis/'.$devis->getKey().'/soumettre');

        $reponse->assertStatus(404);
        $this->assertRessourceIntrouvable($reponse);
    }

    /**
     * MESURE 6/9 — GET /suivi/validations-devis.
     * Aucune recherche prealable : ValidationDevisController::index appelle
     * authorize('viewAny', ValidationDevis::class) AVANT toute requete
     * (API-L4 le dit explicitement). La Policy EST atteinte.
     */
    public function test_mesure_get_validations_devis_rend_403(): void
    {
        $this->devisEnValidationAvecLigneEnAttente();

        $reponse = $this->requeteAdmin()->getJson('/api/v1/suivi/validations-devis');

        $reponse->assertStatus(403);
        $this->assertRefusDePolicy($reponse);
    }

    /**
     * MESURE 7/9 — POST /suivi/devis/{id}/validation.
     * ValidationDevisController::decider charge le devis par findOrFail(),
     * PUIS cherche la ligne de validation 'en_attente' (abort(404) si
     * absente), et n'appelle authorize('valider', ...) qu'ensuite. La
     * fixture porte une ligne 'en_attente' REELLE : le 404 mesure ne peut
     * donc pas venir de son absence.
     */
    public function test_mesure_post_devis_id_validation_rend_404(): void
    {
        $devis = $this->devisEnValidationAvecLigneEnAttente();

        $reponse = $this->requeteAdmin()->postJson(
            '/api/v1/suivi/devis/'.$devis->getKey().'/validation',
            ['decision' => 'approuve']
        );

        $reponse->assertStatus(404);
        $this->assertRessourceIntrouvable($reponse);
    }

    /**
     * MESURE 8/9 — POST /suivi/devis/{id}/pdf.
     * PdfDevisController::generer charge le devis par findOrFail() avant
     * authorize(). Deja mesure par
     * PdfDevisHttpTest::test_post_pdf_refuse_pour_un_admin_groupe.
     */
    public function test_mesure_post_devis_id_pdf_rend_404(): void
    {
        $devis = $this->devisFigeNumerote();

        $reponse = $this->requeteAdmin()->postJson('/api/v1/suivi/devis/'.$devis->getKey().'/pdf');

        $reponse->assertStatus(404);
        $this->assertRessourceIntrouvable($reponse);
    }

    /**
     * MESURE 9/9 — POST /suivi/devis/{id}/version.
     * VersionDevisController::store charge le devis source par findOrFail()
     * avant authorize().
     */
    public function test_mesure_post_devis_id_version_rend_404(): void
    {
        $devis = $this->devisFigeNumerote();

        $reponse = $this->requeteAdmin()->postJson('/api/v1/suivi/devis/'.$devis->getKey().'/version');

        $reponse->assertStatus(404);
        $this->assertRessourceIntrouvable($reponse);
    }

    // =================================================================
    // CONTRE-EPREUVE : le 404 mesure n'est PAS un refus de droit deguise
    // =================================================================

    /**
     * CONTRE-EPREUVE — sur le MEME devis, avec le MEME en-tete de
     * contexte, un compte qui a bien un perimetre commercial (l'auteur
     * commercial) obtient une reponse NON-404 sur les chemins {id}. Sans
     * cette contre-epreuve, les 404 mesures ci-dessus pourraient encore
     * s'expliquer par une fixture mal montee (devis inexistant, id
     * errone) plutot que par le Global Scope.
     */
    public function test_contre_epreuve_le_meme_devis_est_bien_atteignable_par_son_auteur(): void
    {
        $devis = $this->devisBrouillonAvecLigne();

        Auth::forgetGuards();

        $reponse = $this
            ->withHeader('Authorization', 'Bearer '.$this->commercial->createToken('api')->plainTextToken)
            ->getJson('/api/v1/suivi/devis/'.$devis->getKey().'/lignes');

        $reponse->assertStatus(200);
    }
}
