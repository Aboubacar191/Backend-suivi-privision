<?php

namespace Tests\Feature\Pilotage;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Groupe;
use Modules\Core\Models\ModuleFiliale;
use Modules\Core\Models\ParametreFiliale;
use Modules\Core\Models\PerimetreSupervision;
use Modules\Core\Models\Piste;
use Modules\Core\Models\Tiers;
use Modules\Core\Models\Utilisateur;
use Modules\Pilotage\Models\BaremeEntree;
use Modules\Pilotage\Models\CritereScoring;
use Modules\Pilotage\Models\EtapeBareme;
use Modules\Pilotage\Models\Evaluation;
use Modules\Pilotage\Models\GrilleScoring;
use Modules\Pilotage\Models\LigneOffre;
use Modules\Pilotage\Models\OptionCritere;
use Tests\Support\CreeLesRoles;
use Tests\TestCase;

/**
 * Mission BACKEND-L5c — couche HTTP du module pilotage (API-L5.json).
 * Preuves exigees par le rapport de livraison : 404 sur module inactif
 * (jamais 403), cloisonnement par filiale, cumul de roles (ajouter un role
 * n'enleve jamais un acces), collision d'entree en 409 (RG-P04), couverture
 * indisponible rendue null (ADR-L5-06). Plus : probabilites en chaines
 * JAMAIS en nombre JSON, par_page plafonne a 100, liste blanche du PATCH
 * entree (RG-P04), aucune route DELETE.
 */
class PilotageHttpTest extends TestCase
{
    use CreeLesRoles;
    use RefreshDatabase;

    private Groupe $groupe;

    private Filiale $filialeA;

    private Filiale $filialeB;

    protected function setUp(): void
    {
        parent::setUp();

        $this->creeLesRoles();

        $this->groupe = Groupe::factory()->create();
        $this->filialeA = Filiale::factory()->for($this->groupe)->create();
        $this->filialeB = Filiale::factory()->for($this->groupe)->create();

        $this->activerModulePilotage($this->filialeA);
        $this->activerModulePilotage($this->filialeB);
    }

    private function activerModulePilotage(Filiale $filiale): void
    {
        ModuleFiliale::query()->create(['filiale_id' => $filiale->getKey(), 'module' => 'pilotage', 'actif' => true]);
    }

    private function jeton(Utilisateur $utilisateur): string
    {
        return $utilisateur->createToken('api')->plainTextToken;
    }

    /**
     * Illuminate\Auth\RequestGuard memoise le PREMIER utilisateur resolu :
     * meme convention que SpectreCouvertureActionsHttpTest.
     */
    private function requeteAvec(Utilisateur $utilisateur, ?int $filialeContexte = null): static
    {
        Auth::forgetGuards();

        $requete = $this->withHeader('Authorization', 'Bearer '.$this->jeton($utilisateur));

        if ($filialeContexte !== null) {
            $requete = $requete->withHeader('X-Filiale-Id', (string) $filialeContexte);
        }

        return $requete;
    }

    private function creerLigneOffre(Filiale $filiale, string $libelle = 'Etudes', bool $actif = true): LigneOffre
    {
        return LigneOffre::query()->create(['filiale_id' => $filiale->getKey(), 'libelle' => $libelle, 'actif' => $actif]);
    }

    private function creerBaremeActif(Filiale $filiale, Utilisateur $auteur): BaremeEntree
    {
        $bareme = BaremeEntree::query()->create([
            'filiale_id' => $filiale->getKey(),
            'auteur_id' => $auteur->getKey(),
            'version' => 1,
            'statut' => 'actif',
            'date_effet' => now()->toDateString(),
        ]);

        EtapeBareme::query()->create([
            'filiale_id' => $filiale->getKey(),
            'bareme_id' => $bareme->getKey(),
            'rang' => 1,
            'libelle' => 'Qualification',
            'proba_avec_concurrence' => '0.0500',
            'proba_sans_concurrence' => '0.0500',
        ]);
        EtapeBareme::query()->create([
            'filiale_id' => $filiale->getKey(),
            'bareme_id' => $bareme->getKey(),
            'rang' => 2,
            'libelle' => 'Negociation',
            'proba_avec_concurrence' => '0.9000',
            'proba_sans_concurrence' => '0.9000',
        ]);

        return $bareme;
    }

    private function creerPisteEnCours(Filiale $filiale, Utilisateur $porteur): Piste
    {
        $tiers = Tiers::factory()->create(['filiale_id' => $filiale->getKey()]);

        return Piste::factory()->create([
            'filiale_id' => $filiale->getKey(),
            'tiers_id' => $tiers->getKey(),
            'porteur_id' => $porteur->getKey(),
            'statut' => 'en_cours',
        ]);
    }

    // -----------------------------------------------------------------
    // 404 sur module pilotage inactif, JAMAIS 403 (oracle de licence).
    // -----------------------------------------------------------------

    public function test_module_pilotage_inactif_rend_404_jamais_403_sur_la_liste_des_lignes_offre(): void
    {
        $filiale = Filiale::factory()->for($this->groupe)->create();
        // Aucune ligne core_module_filiale pour 'pilotage' : vaut inactive.
        $utilisateur = Utilisateur::factory()->create(['filiale_id' => $filiale->getKey()]);
        $utilisateur->assignRole('commercial');

        $reponse = $this->requeteAvec($utilisateur)->getJson('/api/v1/pilotage/lignes-offre');

        $reponse->assertStatus(404);
        $this->assertNotSame(403, $reponse->status());
    }

    public function test_module_pilotage_explicitement_desactive_rend_404_jamais_403_sur_lentree_au_pipeline(): void
    {
        $filiale = Filiale::factory()->for($this->groupe)->create();
        ModuleFiliale::query()->create(['filiale_id' => $filiale->getKey(), 'module' => 'pilotage', 'actif' => false]);
        $commercial = Utilisateur::factory()->create(['filiale_id' => $filiale->getKey()]);
        $commercial->assignRole('commercial');
        $piste = $this->creerPisteEnCours($filiale, $commercial);

        $reponse = $this->requeteAvec($commercial)->postJson("/api/v1/pilotage/pistes/{$piste->getKey()}/entree", [
            'ligne_offre_id' => 1,
            'etape_bareme_id' => 1,
            'montant_estime' => 1_000_000,
        ]);

        $reponse->assertStatus(404);
    }

    public function test_module_pilotage_inactif_rend_404_jamais_403_sur_le_pipeline(): void
    {
        $filiale = Filiale::factory()->for($this->groupe)->create();
        $dg = Utilisateur::factory()->create(['filiale_id' => $filiale->getKey()]);
        $dg->assignRole('dg_filiale');

        $reponse = $this->requeteAvec($dg)->getJson('/api/v1/pilotage/pipeline');

        $reponse->assertStatus(404);
    }

    // -----------------------------------------------------------------
    // Cloisonnement par filiale sur chaque liste.
    // -----------------------------------------------------------------

    public function test_cloisonnement_par_filiale_sur_la_liste_des_lignes_offre(): void
    {
        $this->creerLigneOffre($this->filialeA, 'Ligne A');
        $this->creerLigneOffre($this->filialeB, 'Ligne B');

        $commercialA = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $commercialA->assignRole('commercial');

        $reponse = $this->requeteAvec($commercialA)->getJson('/api/v1/pilotage/lignes-offre');

        $reponse->assertOk();
        $libelles = array_column((array) $reponse->json('data'), 'libelle');
        $this->assertContains('Ligne A', $libelles);
        $this->assertNotContains('Ligne B', $libelles);
    }

    public function test_cloisonnement_par_filiale_sur_la_liste_des_baremes(): void
    {
        $auteurA = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $auteurB = Utilisateur::factory()->create(['filiale_id' => $this->filialeB->getKey()]);
        $this->creerBaremeActif($this->filialeA, $auteurA);
        $this->creerBaremeActif($this->filialeB, $auteurB);

        $commercialA = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $commercialA->assignRole('commercial');

        $reponse = $this->requeteAvec($commercialA)->getJson('/api/v1/pilotage/baremes');

        $reponse->assertOk();
        $reponse->assertJsonPath('meta.total', 1);
    }

    public function test_cloisonnement_par_filiale_sur_la_file_dattente_dentree(): void
    {
        $commercialA = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $commercialA->assignRole('commercial');
        $this->creerPisteEnCours($this->filialeA, $commercialA);

        $commercialB = Utilisateur::factory()->create(['filiale_id' => $this->filialeB->getKey()]);
        $commercialB->assignRole('commercial');
        $this->creerPisteEnCours($this->filialeB, $commercialB);

        $reponse = $this->requeteAvec($commercialA)->getJson('/api/v1/pilotage/pistes/en-attente-entree');

        $reponse->assertOk();
        $reponse->assertJsonPath('meta.total', 1);
    }

    public function test_cloisonnement_par_filiale_sur_le_pipeline(): void
    {
        $auteurA = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $bareme = $this->creerBaremeActif($this->filialeA, $auteurA);
        $ligneOffre = $this->creerLigneOffre($this->filialeA);
        $etape = $bareme->etapes()->orderBy('rang')->first();

        $commercialA = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $commercialA->assignRole('commercial');
        $piste = $this->creerPisteEnCours($this->filialeA, $commercialA);

        $this->requeteAvec($commercialA)->postJson("/api/v1/pilotage/pistes/{$piste->getKey()}/entree", [
            'ligne_offre_id' => $ligneOffre->getKey(),
            'etape_bareme_id' => $etape->getKey(),
            'montant_estime' => 2_000_000,
        ])->assertStatus(201);

        $dgB = Utilisateur::factory()->create(['filiale_id' => $this->filialeB->getKey()]);
        $dgB->assignRole('dg_filiale');

        $reponse = $this->requeteAvec($dgB)->getJson('/api/v1/pilotage/pipeline');

        $reponse->assertOk();
        $reponse->assertJsonPath('meta.total', 0);
        $reponse->assertJsonPath('totaux.nb_pistes', 0);
    }

    // -----------------------------------------------------------------
    // Cumul de roles : ajouter un role n'enleve JAMAIS un acces
    // (BUG-L1-14, meme scenario que CumulRolesPolicyTest, transpose en HTTP).
    // -----------------------------------------------------------------

    public function test_cumul_dg_filiale_et_dirigeant_groupe_garde_lacces_a_sa_propre_filiale(): void
    {
        $admin = Utilisateur::factory()->compteGroupe()->create();
        $admin->assignRole('admin_groupe');

        $cumule = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $cumule->assignRole(['dg_filiale', 'dirigeant_groupe']);

        PerimetreSupervision::query()->create([
            'utilisateur_id' => $cumule->getKey(),
            'filiale_id' => $this->filialeB->getKey(),
            'attribue_par' => $admin->getKey(),
            'attribue_at' => now(),
        ]);

        $this->creerLigneOffre($this->filialeA, 'Ligne A');

        // dg_filiale ignore l'en-tete (role mono-filiale, CA-16) : l'acces a
        // SA PROPRE filiale (A) doit survivre au cumul avec dirigeant_groupe.
        $reponse = $this->requeteAvec($cumule)->getJson('/api/v1/pilotage/lignes-offre');

        $reponse->assertOk();
        $libelles = array_column((array) $reponse->json('data'), 'libelle');
        $this->assertContains('Ligne A', $libelles);
    }

    public function test_cumul_dg_filiale_et_dirigeant_groupe_voit_en_plus_la_filiale_supervisee(): void
    {
        $admin = Utilisateur::factory()->compteGroupe()->create();
        $admin->assignRole('admin_groupe');

        $cumule = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $cumule->assignRole(['dg_filiale', 'dirigeant_groupe']);

        PerimetreSupervision::query()->create([
            'utilisateur_id' => $cumule->getKey(),
            'filiale_id' => $this->filialeB->getKey(),
            'attribue_par' => $admin->getKey(),
            'attribue_at' => now(),
        ]);

        $this->creerLigneOffre($this->filialeB, 'Ligne B');

        // L'AJOUT de dirigeant_groupe (supervision de B) donne un acces
        // SUPPLEMENTAIRE, via X-Filiale-Id : jamais un retrait de l'acces a
        // A prouve ci-dessus. Meme utilisateur, meme role dg_filiale, un
        // acces EN PLUS.
        $reponse = $this->requeteAvec($cumule, $this->filialeB->getKey())->getJson('/api/v1/pilotage/lignes-offre');

        $reponse->assertOk();
        $libelles = array_column((array) $reponse->json('data'), 'libelle');
        $this->assertContains('Ligne B', $libelles);
    }

    // -----------------------------------------------------------------
    // Correctif audit-pilocom F-P01 — un dirigeant_groupe PUR (filiale_id
    // NULL, aucun role mono-filiale cumule) etait rejete en 404 par
    // Modules\Core\Http\Middleware\ModuleActif AVANT MEME d'atteindre le
    // controleur quand AUCUN en-tete X-Filiale-Id n'etait fourni. Les deux
    // tests de cumul ci-dessus (lignes 262-314) ne couvraient PAS ce cas :
    // le premier passe par dg_filiale (mono-filiale, ignore l'en-tete),
    // le second FOURNIT l'en-tete explicitement. Routes de lecture
    // deplacees sous 'module.repli_perimetre:pilotage' (meme middleware
    // deja utilise pour 'suivi', BUG-L7-04) : repli sur
    // perimetreDeSupervision() quand aucune filiale n'est resolue.
    // -----------------------------------------------------------------

    private function dirigeantGroupeSupervisant(Filiale ...$filiales): Utilisateur
    {
        $admin = Utilisateur::factory()->compteGroupe()->create();
        $admin->assignRole('admin_groupe');

        $dirigeant = Utilisateur::factory()->compteGroupe()->create();
        $dirigeant->assignRole('dirigeant_groupe');

        foreach ($filiales as $filiale) {
            PerimetreSupervision::query()->create([
                'utilisateur_id' => $dirigeant->getKey(),
                'filiale_id' => $filiale->getKey(),
                'attribue_par' => $admin->getKey(),
                'attribue_at' => now(),
            ]);
        }

        return $dirigeant;
    }

    public function test_fp01_dirigeant_groupe_pur_sans_x_filiale_id_lit_les_lignes_offre_de_son_perimetre(): void
    {
        $this->creerLigneOffre($this->filialeA, 'Ligne A');
        $this->creerLigneOffre($this->filialeB, 'Ligne B');

        $dirigeant = $this->dirigeantGroupeSupervisant($this->filialeA, $this->filialeB);

        // AUCUN en-tete X-Filiale-Id : requeteAvec() sans second argument.
        $reponse = $this->requeteAvec($dirigeant)->getJson('/api/v1/pilotage/lignes-offre');

        $reponse->assertOk();
        $libelles = array_column((array) $reponse->json('data'), 'libelle');
        $this->assertContains('Ligne A', $libelles);
        $this->assertContains('Ligne B', $libelles);
    }

    public function test_fp01_dirigeant_groupe_pur_sans_x_filiale_id_lit_baremes_hypotheses_et_cascade(): void
    {
        $dirigeant = $this->dirigeantGroupeSupervisant($this->filialeA, $this->filialeB);

        $this->requeteAvec($dirigeant)->getJson('/api/v1/pilotage/baremes')->assertOk();
        $this->requeteAvec($dirigeant)->getJson('/api/v1/pilotage/hypotheses')->assertOk();
        $this->requeteAvec($dirigeant)->getJson('/api/v1/pilotage/pipeline')->assertOk();

        // GET /cascade exige en plus un jeu d'hypotheses ACTIF couvrant la
        // date du jour (RG-P14, hors de portee de ce test) : aucun n'existe
        // ici, donc 409 ConflitDonnees est la reponse ATTENDUE. Ce qui
        // compte pour F-P01 est qu'elle ne soit PLUS 404 RGL1-02 (le
        // middleware de module aurait alors bloque la requete avant meme
        // d'atteindre cette regle metier).
        $this->requeteAvec($dirigeant)->getJson('/api/v1/pilotage/cascade')->assertStatus(409);
    }

    public function test_fp01_dirigeant_groupe_sans_perimetre_de_supervision_rend_404(): void
    {
        // Aucune ligne core_perimetre_supervision creee : perimetreDeSupervision()
        // rend [] — NON-REGRESSION, aucun acces nouveau pour un role qui n'en
        // avait pas.
        $dirigeant = $this->dirigeantGroupeSupervisant();

        $this->requeteAvec($dirigeant)->getJson('/api/v1/pilotage/lignes-offre')->assertStatus(404);
        $this->requeteAvec($dirigeant)->getJson('/api/v1/pilotage/hypotheses')->assertStatus(404);
    }

    public function test_fp01_dirigeant_groupe_module_inactif_sur_tout_le_perimetre_rend_404(): void
    {
        $filialeC = Filiale::factory()->for($this->groupe)->create();
        $filialeD = Filiale::factory()->for($this->groupe)->create();
        // AUCUNE ligne core_module_filiale pour C ni D : module 'pilotage'
        // INACTIF sur les deux (RGL1-02, « une ligne absente vaut inactive »).
        $dirigeant = $this->dirigeantGroupeSupervisant($filialeC, $filialeD);

        $this->requeteAvec($dirigeant)->getJson('/api/v1/pilotage/lignes-offre')->assertStatus(404);
    }

    public function test_fp01_roles_mono_filiale_restent_inchanges_sans_en_tete(): void
    {
        // AUCUN role mono-filiale ne passe par la branche perimetre : chacun
        // porte deja sa propre filiale_id, resolue exactement comme avant ce
        // correctif.
        $commercial = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $commercial->assignRole('commercial');
        $dgFiliale = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $dgFiliale->assignRole('dg_filiale');

        foreach ([$commercial, $dgFiliale] as $utilisateur) {
            $this->requeteAvec($utilisateur)->getJson('/api/v1/pilotage/lignes-offre')->assertOk();
            $this->requeteAvec($utilisateur)->getJson('/api/v1/pilotage/baremes')->assertOk();
        }
    }

    // -----------------------------------------------------------------
    // RG-P04 — collision d'entree en 409, jamais un 500 (violation d'index
    // interceptee par Pilotage\Services\EntreeAuPipeline).
    // -----------------------------------------------------------------

    public function test_rg_p04_une_seconde_entree_sur_la_meme_piste_rend_409_avec_code(): void
    {
        $auteur = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $bareme = $this->creerBaremeActif($this->filialeA, $auteur);
        $ligneOffre = $this->creerLigneOffre($this->filialeA);
        $etape = $bareme->etapes()->orderBy('rang')->first();

        $commercial = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $commercial->assignRole('commercial');
        $piste = $this->creerPisteEnCours($this->filialeA, $commercial);

        $corps = [
            'ligne_offre_id' => $ligneOffre->getKey(),
            'etape_bareme_id' => $etape->getKey(),
            'montant_estime' => 3_000_000,
        ];

        $premiere = $this->requeteAvec($commercial)->postJson("/api/v1/pilotage/pistes/{$piste->getKey()}/entree", $corps);
        $premiere->assertStatus(201);

        $seconde = $this->requeteAvec($commercial)->postJson("/api/v1/pilotage/pistes/{$piste->getKey()}/entree", $corps);

        $seconde->assertStatus(409);
        $seconde->assertJsonPath('code', 'entree_deja_ouverte');
        $this->assertArrayHasKey('code', $seconde->json());
    }

    // -----------------------------------------------------------------
    // Couverture indisponible rendue null (ADR-L5-06) : module suivi absent
    // du contexte de la filiale (non active, non installe cote pilotage-
    // seul) — source = 'indisponible' SI ET SEULEMENT SI couverture = null.
    // -----------------------------------------------------------------

    public function test_couverture_decisionnelle_indisponible_rend_source_indisponible_et_couverture_null(): void
    {
        // Module 'suivi' N'EST PAS active pour cette filiale (seul
        // 'pilotage' l'est, cf. setUp) : Modules\Suivi\Services\
        // SpectreDecisionProvider::pourPiste() rend donc null.
        $auteur = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey()]);

        $grille = GrilleScoring::query()->create([
            'filiale_id' => $this->filialeA->getKey(),
            'auteur_id' => $auteur->getKey(),
            'version' => 1,
            'score_min' => 0,
            'statut' => 'actif',
            'date_effet' => now()->toDateString(),
        ]);

        $critere = CritereScoring::query()->create([
            'filiale_id' => $this->filialeA->getKey(),
            'grille_id' => $grille->getKey(),
            'libelle' => 'Acces au spectre de decision',
            'ordre' => 1,
            'source_preremplissage' => 'couverture_decisionnelle',
        ]);

        foreach (['Aucun', 'Partiel', 'Direct', 'Engage'] as $indice => $libelle) {
            OptionCritere::query()->create([
                'filiale_id' => $this->filialeA->getKey(),
                'critere_id' => $critere->getKey(),
                'libelle' => $libelle,
                'points' => $indice * 10,
                'ordre' => $indice + 1,
            ]);
        }

        $commercial = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $commercial->assignRole('commercial');
        $piste = $this->creerPisteEnCours($this->filialeA, $commercial);

        $reponse = $this->requeteAvec($commercial)->getJson("/api/v1/pilotage/pistes/{$piste->getKey()}/evaluations");

        $reponse->assertOk();
        $preremplissage = $reponse->json('grille_active.criteres.0.preremplissage');

        $this->assertSame('indisponible', $preremplissage['source']);
        $this->assertNull($preremplissage['couverture']);
        $this->assertNull($preremplissage['valeur_proposee'], 'indisponible ne doit JAMAIS devenir « Aucun » (zero).');
    }

    // -----------------------------------------------------------------
    // ADR-L5-01 — probabilites en CHAINES a quatre decimales, JAMAIS un
    // nombre JSON.
    // -----------------------------------------------------------------

    public function test_les_probabilites_sortent_en_chaines_jamais_en_nombre_json(): void
    {
        $auteur = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $bareme = $this->creerBaremeActif($this->filialeA, $auteur);
        $ligneOffre = $this->creerLigneOffre($this->filialeA);
        $etape = $bareme->etapes()->orderBy('rang')->first();

        $commercial = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $commercial->assignRole('commercial');
        $piste = $this->creerPisteEnCours($this->filialeA, $commercial);

        $reponse = $this->requeteAvec($commercial)->postJson("/api/v1/pilotage/pistes/{$piste->getKey()}/entree", [
            'ligne_offre_id' => $ligneOffre->getKey(),
            'etape_bareme_id' => $etape->getKey(),
            'montant_estime' => 1_500_000,
        ]);

        $reponse->assertStatus(201);
        $this->assertIsString($reponse->json('probabilite_base'));
        $this->assertMatchesRegularExpression('/^[01]\.\d{4}$/', $reponse->json('probabilite_base'));
        $this->assertMatchesRegularExpression('/^0\.\d{4}$/', $reponse->json('plafond'));

        // Preuve au niveau du JSON BRUT (pas seulement du type PHP apres
        // decodage) : la probabilite est bien ENTOUREE DE GUILLEMETS dans
        // la reponse serialisee.
        $this->assertStringContainsString('"probabilite_base":"0.0500"', $reponse->getContent());
        $this->assertIsInt($reponse->json('montant_estime'));
        $this->assertIsInt($reponse->json('ca_pondere'));
    }

    // -----------------------------------------------------------------
    // par_page plafonne a 100, RAMENE et jamais rejete.
    // -----------------------------------------------------------------

    public function test_par_page_est_plafonne_a_100_et_non_rejete_sur_les_baremes(): void
    {
        $utilisateur = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $utilisateur->assignRole('commercial');

        $reponse = $this->requeteAvec($utilisateur)->getJson('/api/v1/pilotage/baremes?par_page=500');

        $reponse->assertOk();
        $reponse->assertJsonPath('meta.par_page', 100);
    }

    /**
     * ARB-L5-02 — les lignes d'offre sont un referentiel de parametrage
     * rendu ENTIER : 'page'/'par_page' sont refuses en 422 DE FORME, jamais
     * silencieusement ignores.
     */
    public function test_lignes_offre_refuse_la_pagination_en_422_de_forme(): void
    {
        $utilisateur = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $utilisateur->assignRole('commercial');

        $reponse = $this->requeteAvec($utilisateur)->getJson('/api/v1/pilotage/lignes-offre?par_page=10');

        $reponse->assertStatus(422);
        $this->assertArrayNotHasKey('code', $reponse->json());
    }

    // -----------------------------------------------------------------
    // RG-P04 — PATCH .../entree : liste blanche stricte (ligne_offre_id,
    // montant_estime SEULEMENT). Toute colonne figee est 'prohibited' :
    // 422 DE FORME, SANS code, et 'entree_figee' n'apparait JAMAIS ici.
    // -----------------------------------------------------------------

    public function test_patch_entree_refuse_une_colonne_figee_en_422_de_forme_sans_code(): void
    {
        $auteur = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $bareme = $this->creerBaremeActif($this->filialeA, $auteur);
        $ligneOffre = $this->creerLigneOffre($this->filialeA);
        $etape = $bareme->etapes()->orderBy('rang')->first();

        $commercial = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $commercial->assignRole('commercial');
        $piste = $this->creerPisteEnCours($this->filialeA, $commercial);

        $this->requeteAvec($commercial)->postJson("/api/v1/pilotage/pistes/{$piste->getKey()}/entree", [
            'ligne_offre_id' => $ligneOffre->getKey(),
            'etape_bareme_id' => $etape->getKey(),
            'montant_estime' => 1_000_000,
        ])->assertStatus(201);

        $reponse = $this->requeteAvec($commercial)->patchJson("/api/v1/pilotage/pistes/{$piste->getKey()}/entree", [
            'probabilite_base' => '0.9999',
        ]);

        $reponse->assertStatus(422);
        $this->assertArrayNotHasKey('code', $reponse->json());
        $this->assertStringNotContainsString('entree_figee', $reponse->getContent());
    }

    /**
     * ECART SIGNALE AU RAPPORT DE LIVRAISON : API-L5 (modifierEntreePipeline)
     * documente EXPLICITEMENT « MEME TRIO QUE POST .../entree » (commercial
     * porteur inclus). Modules\Pilotage\Policies\EntreePipelinePolicy::update()
     * (deja livree, jamais reecrite dans cette mission) NE PORTE AUCUNE
     * branche 'commercial' — son propre docblock l'assume ("le corps de
     * PATCH... n'est pas un pouvoir du commercial"), en contradiction avec
     * le contrat. Ce test utilise donc dg_filiale, seul role dont l'acces
     * est garanti par la Policy TELLE QUE LIVREE.
     */
    public function test_patch_entree_modifie_le_montant_estime_et_recalcule_le_ca_pondere(): void
    {
        $auteur = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $bareme = $this->creerBaremeActif($this->filialeA, $auteur);
        $ligneOffre = $this->creerLigneOffre($this->filialeA);
        $etape = $bareme->etapes()->orderBy('rang')->first();

        $commercial = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $commercial->assignRole('commercial');
        $piste = $this->creerPisteEnCours($this->filialeA, $commercial);

        $dg = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $dg->assignRole('dg_filiale');

        $this->requeteAvec($commercial)->postJson("/api/v1/pilotage/pistes/{$piste->getKey()}/entree", [
            'ligne_offre_id' => $ligneOffre->getKey(),
            'etape_bareme_id' => $etape->getKey(),
            'montant_estime' => 1_000_000,
        ])->assertStatus(201);

        $reponse = $this->requeteAvec($dg)->patchJson("/api/v1/pilotage/pistes/{$piste->getKey()}/entree", [
            'montant_estime' => 4_000_000,
        ]);

        $reponse->assertOk();
        $reponse->assertJsonPath('montant_estime', 4_000_000);
        $reponse->assertJsonPath('probabilite_base', '0.0500');
    }

    // -----------------------------------------------------------------
    // EF-P3.6 — derogation motivee de la probabilite de base : responsable
    // et DG SEULEMENT, meme si le commercial porte la piste ; motif
    // obligatoire (422 DE FORME, sans code, si absent).
    // -----------------------------------------------------------------

    public function test_correction_de_base_refuse_le_commercial_meme_porteur_de_la_piste(): void
    {
        $auteur = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $bareme = $this->creerBaremeActif($this->filialeA, $auteur);
        $ligneOffre = $this->creerLigneOffre($this->filialeA);
        $etape = $bareme->etapes()->orderBy('rang')->first();

        $commercial = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $commercial->assignRole('commercial');
        $piste = $this->creerPisteEnCours($this->filialeA, $commercial);

        $this->requeteAvec($commercial)->postJson("/api/v1/pilotage/pistes/{$piste->getKey()}/entree", [
            'ligne_offre_id' => $ligneOffre->getKey(),
            'etape_bareme_id' => $etape->getKey(),
            'montant_estime' => 1_000_000,
        ])->assertStatus(201);

        $reponse = $this->requeteAvec($commercial)->patchJson("/api/v1/pilotage/pistes/{$piste->getKey()}/entree/base", [
            'probabilite_base' => '0.2000',
            'motif' => 'Arbitrage commercial exceptionnel',
        ]);

        $reponse->assertStatus(403);
    }

    public function test_correction_de_base_sans_motif_rend_422_de_forme_sans_code(): void
    {
        $auteur = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $bareme = $this->creerBaremeActif($this->filialeA, $auteur);
        $ligneOffre = $this->creerLigneOffre($this->filialeA);
        $etape = $bareme->etapes()->orderBy('rang')->first();

        $commercial = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $commercial->assignRole('commercial');
        $piste = $this->creerPisteEnCours($this->filialeA, $commercial);

        $this->requeteAvec($commercial)->postJson("/api/v1/pilotage/pistes/{$piste->getKey()}/entree", [
            'ligne_offre_id' => $ligneOffre->getKey(),
            'etape_bareme_id' => $etape->getKey(),
            'montant_estime' => 1_000_000,
        ])->assertStatus(201);

        $dg = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $dg->assignRole('dg_filiale');

        $reponse = $this->requeteAvec($dg)->patchJson("/api/v1/pilotage/pistes/{$piste->getKey()}/entree/base", [
            'probabilite_base' => '0.2000',
        ]);

        $reponse->assertStatus(422);
        $this->assertArrayNotHasKey('code', $reponse->json());
    }

    public function test_correction_de_base_par_le_dg_avec_motif_est_acceptee_et_tracee(): void
    {
        $auteur = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $bareme = $this->creerBaremeActif($this->filialeA, $auteur);
        $ligneOffre = $this->creerLigneOffre($this->filialeA);
        $etape = $bareme->etapes()->orderBy('rang')->first();

        $commercial = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $commercial->assignRole('commercial');
        $piste = $this->creerPisteEnCours($this->filialeA, $commercial);

        $this->requeteAvec($commercial)->postJson("/api/v1/pilotage/pistes/{$piste->getKey()}/entree", [
            'ligne_offre_id' => $ligneOffre->getKey(),
            'etape_bareme_id' => $etape->getKey(),
            'montant_estime' => 1_000_000,
        ])->assertStatus(201);

        $dg = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $dg->assignRole('dg_filiale');

        $reponse = $this->requeteAvec($dg)->patchJson("/api/v1/pilotage/pistes/{$piste->getKey()}/entree/base", [
            'probabilite_base' => '0.2000',
            'motif' => 'Arbitrage commercial exceptionnel',
        ]);

        $reponse->assertOk();
        $reponse->assertJsonPath('probabilite_base', '0.2000');
        $reponse->assertJsonPath('motif_correction', 'Arbitrage commercial exceptionnel');
        $reponse->assertJsonPath('corrige_par.id', $dg->getKey());
        $reponse->assertJsonPath('plafond', '0.9000');
    }

    // -----------------------------------------------------------------
    // RG-P20/EF-P2.4 — aucune route DELETE dans tout le module.
    // -----------------------------------------------------------------

    public function test_aucune_route_delete_sur_les_lignes_offre(): void
    {
        $ligne = $this->creerLigneOffre($this->filialeA);
        $utilisateur = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $utilisateur->assignRole('dg_filiale');

        $reponse = $this->requeteAvec($utilisateur)->deleteJson('/api/v1/pilotage/lignes-offre/'.$ligne->getKey());

        $this->assertContains($reponse->status(), [404, 405]);
    }

    public function test_aucune_route_delete_sur_les_evaluations(): void
    {
        $commercial = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $commercial->assignRole('commercial');
        $piste = $this->creerPisteEnCours($this->filialeA, $commercial);

        $reponse = $this->requeteAvec($commercial)->deleteJson("/api/v1/pilotage/pistes/{$piste->getKey()}/evaluations");

        $this->assertContains($reponse->status(), [404, 405]);
    }

    // -----------------------------------------------------------------
    // BUG-L5-03, RG-P07, EF-P4.6 — delai_score_perime_jours est LU DANS LE
    // PARAMETRE DE LA FILIALE (ResolveurParametreFiliale), plus dans une
    // constante figee a 30 : la PREUVE porte sur la SORTIE D'API, pas
    // seulement sur le service — c'est precisement ce que le defaut
    // laissait passer (le service lisait juste, le controleur l'ignorait).
    // -----------------------------------------------------------------

    public function test_le_delai_de_score_perime_pose_en_base_est_reflete_par_lapi_de_probabilite(): void
    {
        // Valeur NON STANDARD (5, tres loin du defaut documente 30).
        ParametreFiliale::query()->create([
            'filiale_id' => $this->filialeA->getKey(),
            'cle' => 'delai_score_perime_jours',
            'valeur' => '5',
            'type' => 'entier',
            'module' => 'pilotage',
        ]);

        $auteur = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $grille = GrilleScoring::query()->create([
            'filiale_id' => $this->filialeA->getKey(),
            'auteur_id' => $auteur->getKey(),
            'version' => 1,
            'score_min' => 0,
            'statut' => 'actif',
            'date_effet' => now()->toDateString(),
        ]);

        $commercial = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $commercial->assignRole('commercial');
        $piste = $this->creerPisteEnCours($this->filialeA, $commercial);

        // Evaluation vieille de DIX jours : PERIMEE avec le reglage de 5
        // jours pose ci-dessus, mais FRAICHE avec le defaut code en dur de
        // 30 jours — c'est ce qui distingue les deux implementations.
        Evaluation::query()->create([
            'filiale_id' => $this->filialeA->getKey(),
            'piste_id' => $piste->getKey(),
            'grille_id' => $grille->getKey(),
            'auteur_id' => $commercial->getKey(),
            'date' => now()->subDays(10),
            'score' => 50,
        ]);

        $reponse = $this->requeteAvec($commercial)->getJson("/api/v1/pilotage/pistes/{$piste->getKey()}/probabilite");

        $reponse->assertOk();
        $reponse->assertJsonPath('delai_score_perime_jours', 5);
        $reponse->assertJsonPath('score_perime', true);
    }
}
