<?php

namespace Tests\Feature\Pilotage;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Groupe;
use Modules\Core\Models\JournalAudit;
use Modules\Core\Models\ModuleFiliale;
use Modules\Core\Models\PerimetreSupervision;
use Modules\Core\Models\Piste;
use Modules\Core\Models\Tiers;
use Modules\Core\Models\Utilisateur;
use Modules\Pilotage\Models\BaremeEntree;
use Modules\Pilotage\Models\CascadeCalculee;
use Modules\Pilotage\Models\EntreePipeline;
use Modules\Pilotage\Models\EtapeBareme;
use Modules\Pilotage\Models\JeuHypotheses;
use Modules\Pilotage\Models\LigneOffre;
use Modules\Pilotage\Models\SuiviPeriode;
use Tests\Support\CreeLesRoles;
use Tests\Support\LitClasseurXlsx;
use Tests\TestCase;

/**
 * L7e — x-exports « pilotage » (API-L7.json, NON PUBLIES DANS 'paths',
 * ARB-L7-07) : GET /pilotage/exports/{pipeline,cascade,suivi-mensuel}.
 *
 * MEME DISCIPLINE DE PREUVE QUE tests/Feature/Suivi/ExportsHttpTest.php.
 */
class ExportsHttpTest extends TestCase
{
    use CreeLesRoles;
    use LitClasseurXlsx;
    use RefreshDatabase;

    private const CONTENT_TYPE = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';

    private Groupe $groupe;

    private Filiale $filiale;

    private Utilisateur $commercial;

    /**
     * Modules\Pilotage\Policies\JeuHypothesesPolicy::view() n'accorde la
     * branche 'commercial' QUE s'il porte une ligne pilotage.
     * repartition_commercial pour LE JEU precis (Modules\Pilotage\
     * Http\Controllers\Concerns\ResoutJeuHypotheses, ADR-L6-09,
     * « autorisation par delegation »). cascade() et suiviMensuel()
     * DELEGUENT a cette Policy EXISTANTE (Modules\Pilotage\Http\Controllers\
     * ExportController) : leurs tests utilisent donc $dgFiliale
     * (branche filiale_id === jeu->filiale_id, sans condition de
     * repartition) plutot que $this->commercial — CE N'EST PAS UNE
     * RESTRICTION DE L'EXPORT LUI-MEME, c'est la Policy du jeu, deja geree
     * ailleurs et non retestee ici (tests/Feature/Pilotage/
     * Policies/JeuHypothesesPolicyTest.php).
     */
    private Utilisateur $dgFiliale;

    /** @var array<int, array{0: BaremeEntree, 1: EtapeBareme}> */
    private array $baremes = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->creeLesRoles();

        $this->groupe = Groupe::factory()->create();
        $this->filiale = Filiale::factory()->for($this->groupe)->create();
        ModuleFiliale::query()->create(['filiale_id' => $this->filiale->getKey(), 'module' => 'pilotage', 'actif' => true]);

        $this->commercial = Utilisateur::factory()->for($this->filiale, 'filiale')->create();
        $this->commercial->assignRole('commercial');

        $this->dgFiliale = Utilisateur::factory()->for($this->filiale, 'filiale')->create();
        $this->dgFiliale->assignRole('dg_filiale');
    }

    private function requeteAvec(Utilisateur $utilisateur): static
    {
        return $this->withHeader('Authorization', 'Bearer '.$utilisateur->createToken('api')->plainTextToken);
    }

    private function utilisateurSansRole(Filiale $filiale): Utilisateur
    {
        return Utilisateur::factory()->for($filiale, 'filiale')->create();
    }

    /**
     * LECTURE PAR DB::table() — voir le docblock jumeau dans
     * tests/Feature/Suivi/ExportsHttpTest.php::assertJournalExport().
     */
    private function assertJournalExport(string $ressource, int $nombreLignes): void
    {
        $ligne = DB::table('core_journal_audit')->where('action', 'export')->where('objet_type', $ressource)->latest('id')->first();

        $this->assertNotNull($ligne, "Aucune ligne de journal_audit pour l'export {$ressource}.");

        $apres = json_decode((string) $ligne->apres, true);

        $this->assertIsArray($apres);
        $this->assertSame($nombreLignes, $apres['nombre_lignes']);
    }

    private function assertClasseurSain(string $contenu): void
    {
        foreach (['pdf_path', 'bon_accord_path', 'logo_path', '.pdf', 'password', 'mot_de_passe', 'token', 'secret', 'api_key'] as $motif) {
            $this->assertStringNotContainsStringIgnoringCase($motif, $contenu, "Le classeur contient « {$motif} ».");
        }
    }

    /**
     * @param  (callable(JeuHypotheses): void)|null  $enBrouillon
     */
    private function jeuActif(Filiale $filiale, int $objectif = 100_000_000, ?callable $enBrouillon = null): JeuHypotheses
    {
        $jeu = JeuHypotheses::factory()->for($filiale, 'filiale')->create(['objectif_ca' => $objectif]);

        if ($enBrouillon !== null) {
            $enBrouillon($jeu);
        }

        $jeu->update([
            'statut' => 'actif',
            'valide_par' => Utilisateur::factory()->for($filiale, 'filiale')->create()->getKey(),
            'valide_at' => now(),
        ]);

        return $jeu->refresh();
    }

    private function ligneOffre(Filiale $filiale, string $libelle = 'Etudes'): LigneOffre
    {
        return LigneOffre::query()->create([
            'filiale_id' => $filiale->getKey(),
            'libelle' => $libelle,
            'ordre' => 1,
            'actif' => true,
        ]);
    }

    /**
     * @return array{0: BaremeEntree, 1: EtapeBareme}
     */
    private function baremeDe(Filiale $filiale, Utilisateur $auteur): array
    {
        $cle = (int) $filiale->getKey();

        if (isset($this->baremes[$cle])) {
            return $this->baremes[$cle];
        }

        $bareme = BaremeEntree::query()->create([
            'filiale_id' => $filiale->getKey(),
            'auteur_id' => $auteur->getKey(),
            'version' => 1,
            'statut' => 'actif',
            'date_effet' => now()->toDateString(),
        ]);

        $etape = EtapeBareme::query()->create([
            'filiale_id' => $filiale->getKey(),
            'bareme_id' => $bareme->getKey(),
            'rang' => 1,
            'libelle' => 'Qualification',
            'proba_avec_concurrence' => '0.2500',
            'proba_sans_concurrence' => '0.2500',
        ]);

        return $this->baremes[$cle] = [$bareme, $etape];
    }

    private function piste(Filiale $filiale, Utilisateur $porteur, string $statut = 'en_cours'): Piste
    {
        $tiers = Tiers::factory()->for($filiale, 'filiale')->create();

        return Piste::factory()->for($filiale, 'filiale')->for($tiers, 'tiers')->for($porteur, 'porteur')->create(['statut' => $statut]);
    }

    private function entreeAuPipeline(Filiale $filiale, Piste $piste, LigneOffre $ligneOffre, Utilisateur $auteur, int $montant): EntreePipeline
    {
        [$bareme, $etape] = $this->baremeDe($filiale, $auteur);

        return EntreePipeline::query()->create([
            'filiale_id' => $filiale->getKey(),
            'piste_id' => $piste->getKey(),
            'ligne_offre_id' => $ligneOffre->getKey(),
            'date_entree' => now()->toDateString(),
            'bareme_id' => $bareme->getKey(),
            'etape_bareme_id' => $etape->getKey(),
            'concurrence_a_entree' => 'inconnu',
            'probabilite_base' => '0.2500',
            'plafond' => '0.9000',
            'auteur_id' => $auteur->getKey(),
            'montant_estime' => $montant,
        ]);
    }

    // ---------------------------------------------------------------
    // pipeline
    // ---------------------------------------------------------------

    public function test_pipeline_nominal_et_contenu_reel(): void
    {
        $ligneOffre = $this->ligneOffre($this->filiale);
        $piste = $this->piste($this->filiale, $this->commercial);
        $this->entreeAuPipeline($this->filiale, $piste, $ligneOffre, $this->commercial, 5_000_000);

        $reponse = $this->requeteAvec($this->commercial)->get('/api/v1/pilotage/exports/pipeline');

        $reponse->assertOk();
        $reponse->assertHeader('Content-Type', self::CONTENT_TYPE);
        $this->assertStringContainsString('pipeline-'.$this->filiale->code.'-', $reponse->headers->get('Content-Disposition'));

        $lignes = $this->lignesDuClasseur($reponse);
        $this->assertCount(2, $lignes);
        $this->assertSame($piste->intitule, $lignes[1][0]);

        $this->assertJournalExport('pipeline', 1);
        $this->assertClasseurSain($this->contenuTextuelDuClasseur($reponse));
    }

    public function test_pipeline_cloisonnement_par_visibilite_et_filiale(): void
    {
        $ligneOffre = $this->ligneOffre($this->filiale);

        $autreCommercial = Utilisateur::factory()->for($this->filiale, 'filiale')->create();
        $autreCommercial->assignRole('commercial');
        $pisteAutrui = $this->piste($this->filiale, $autreCommercial);
        $this->entreeAuPipeline($this->filiale, $pisteAutrui, $ligneOffre, $autreCommercial, 1_000_000);

        $pisteMoi = $this->piste($this->filiale, $this->commercial);
        $this->entreeAuPipeline($this->filiale, $pisteMoi, $ligneOffre, $this->commercial, 2_000_000);

        $reponse = $this->requeteAvec($this->commercial)->get('/api/v1/pilotage/exports/pipeline');

        $lignes = $this->lignesDuClasseur($reponse);
        $this->assertCount(2, $lignes);
        $this->assertSame($pisteMoi->intitule, $lignes[1][0]);
    }

    public function test_pipeline_refus_par_role(): void
    {
        $sansRole = $this->utilisateurSansRole($this->filiale);

        $this->requeteAvec($sansRole)->get('/api/v1/pilotage/exports/pipeline')->assertStatus(403);
    }

    public function test_pipeline_module_inactif_rend_404(): void
    {
        ModuleFiliale::query()->where('filiale_id', $this->filiale->getKey())->update(['actif' => false]);

        $this->requeteAvec($this->commercial)->get('/api/v1/pilotage/exports/pipeline')->assertStatus(404);
    }

    // ---------------------------------------------------------------
    // cascade
    // ---------------------------------------------------------------

    public function test_cascade_nominal_et_contenu_reel(): void
    {
        $ligneOffre = $this->ligneOffre($this->filiale, 'Etudes');

        $jeu = $this->jeuActif($this->filiale, 100_000_000, function (JeuHypotheses $jeu) use ($ligneOffre): void {
            CascadeCalculee::query()->create([
                'filiale_id' => $this->filiale->getKey(),
                'jeu_id' => $jeu->getKey(),
                'ligne_offre_id' => $ligneOffre->getKey(),
                'objectif_ligne' => 50_000_000,
                'affaires' => 5,
                'offres' => 10,
                'pipeline_requis' => 40_000_000,
                'rdv_requis' => 20,
                'pistes_requises' => 30,
                'calcule_at' => now(),
            ]);
            CascadeCalculee::query()->create([
                'filiale_id' => $this->filiale->getKey(),
                'jeu_id' => $jeu->getKey(),
                'ligne_offre_id' => null,
                'objectif_ligne' => 100_000_000,
                'affaires' => 10,
                'offres' => 20,
                'pipeline_requis' => 80_000_000,
                'rdv_requis' => 40,
                'pistes_requises' => 60,
                'calcule_at' => now(),
            ]);
        });

        $reponse = $this->requeteAvec($this->dgFiliale)->get('/api/v1/pilotage/exports/cascade');

        $reponse->assertOk();
        $lignes = $this->lignesDuClasseur($reponse);
        $this->assertCount(3, $lignes); // en-tete + ligne d'offre + total
        $this->assertSame('Etudes', $lignes[1][0]);
        $this->assertSame('Total filiale', $lignes[2][0]);
        $this->assertSame(100_000_000, $lignes[2][1]);

        $this->assertJournalExport('cascade', 2);
        $this->assertClasseurSain($this->contenuTextuelDuClasseur($reponse));
    }

    public function test_cascade_cloisonnement_par_filiale(): void
    {
        $autreFiliale = Filiale::factory()->for($this->groupe)->create();
        $this->jeuActif($autreFiliale);

        $jeu = $this->jeuActif($this->filiale, 100_000_000, function (JeuHypotheses $jeu): void {
            CascadeCalculee::query()->create([
                'filiale_id' => $this->filiale->getKey(),
                'jeu_id' => $jeu->getKey(),
                'ligne_offre_id' => null,
                'objectif_ligne' => 100_000_000,
                'affaires' => 10,
                'offres' => 20,
                'pipeline_requis' => 80_000_000,
                'rdv_requis' => 40,
                'pistes_requises' => 60,
                'calcule_at' => now(),
            ]);
        });

        $reponse = $this->requeteAvec($this->dgFiliale)->get('/api/v1/pilotage/exports/cascade');

        $this->assertCount(2, $this->lignesDuClasseur($reponse));
    }

    /**
     * REFUS PAR LA POLICY DU JEU, PAS PAR UN ROLE INEXISTANT : un compte
     * SANS AUCUN role commercial ne peut meme pas resoudre le jeu (le
     * Global Scope de perimetre commercial lui rend un ensemble vide,
     * jeuActifCouvrant() rendrait alors 409 AVANT toute Policy — cas
     * different, non pertinent ici). LE CAS NEGATIF REEL DE CETTE ROUTE EST
     * DONC $this->commercial SANS ligne pilotage_repartition_commercial
     * pour ce jeu : Modules\Pilotage\Policies\JeuHypothesesPolicy::view()
     * refuse explicitement la branche 'commercial' dans ce cas (403).
     */
    public function test_cascade_refus_par_role(): void
    {
        $this->jeuActif($this->filiale);

        $this->requeteAvec($this->commercial)->get('/api/v1/pilotage/exports/cascade')->assertStatus(403);
    }

    public function test_cascade_module_inactif_rend_404(): void
    {
        $this->jeuActif($this->filiale);
        ModuleFiliale::query()->where('filiale_id', $this->filiale->getKey())->update(['actif' => false]);

        $this->requeteAvec($this->dgFiliale)->get('/api/v1/pilotage/exports/cascade')->assertStatus(404);
    }

    public function test_cascade_sans_jeu_actif_rend_409(): void
    {
        $reponse = $this->requeteAvec($this->commercial)->get('/api/v1/pilotage/exports/cascade');

        $reponse->assertStatus(409);
        $reponse->assertJsonPath('code', 'aucun_jeu_actif');
    }

    /**
     * Correctif audit-pilocom F-P02 — CycleVieJeuHypotheses::jeuActifCouvrant()
     * ne distinguait pas « aucun jeu actif » de « plusieurs filiales du
     * perimetre ont chacune un jeu actif simultane » : ->first() choisissait
     * arbitrairement, sans jamais le signaler. Chemin jamais atteint avant le
     * correctif F-P01 (dirigeant_groupe sans X-Filiale-Id etait rejete en 404
     * par le middleware de module AVANT d'arriver ici) ; reellement
     * executable depuis que ce role atteint ces routes en repli perimetre.
     */
    public function test_cascade_deux_filiales_supervisees_avec_jeu_actif_simultane_rend_409_ambigu(): void
    {
        $filialeB = Filiale::factory()->for($this->groupe)->create();
        ModuleFiliale::query()->create(['filiale_id' => $filialeB->getKey(), 'module' => 'pilotage', 'actif' => true]);

        $this->jeuActif($this->filiale, 111_000_000);
        $this->jeuActif($filialeB, 222_000_000);

        $admin = Utilisateur::factory()->compteGroupe()->create();
        $admin->assignRole('admin_groupe');
        $dirigeant = Utilisateur::factory()->compteGroupe()->create();
        $dirigeant->assignRole('dirigeant_groupe');
        foreach ([$this->filiale, $filialeB] as $f) {
            PerimetreSupervision::query()->create([
                'utilisateur_id' => $dirigeant->getKey(),
                'filiale_id' => $f->getKey(),
                'attribue_par' => $admin->getKey(),
                'attribue_at' => now(),
            ]);
        }

        // AUCUN X-Filiale-Id : repli sur le perimetre de supervision entier
        // (correctif F-P01, module.repli_perimetre:pilotage).
        $reponse = $this->requeteAvec($dirigeant)->get('/api/v1/pilotage/exports/cascade');

        $reponse->assertStatus(409);
        $reponse->assertJsonPath('code', 'jeu_actif_ambigu');
    }

    // ---------------------------------------------------------------
    // suivi-mensuel
    // ---------------------------------------------------------------

    public function test_suivi_mensuel_nominal_et_contenu_reel(): void
    {
        $jeu = $this->jeuActif($this->filiale);

        SuiviPeriode::query()->create([
            'filiale_id' => $this->filiale->getKey(),
            'jeu_id' => $jeu->getKey(),
            'mois' => now()->startOfMonth()->toDateString(),
            'ca_signe' => 10_000_000,
            'affaires' => 2,
            'offres_emises' => 3,
            'rdv_effectues' => 4,
            'pistes_qualifiees' => 5,
            'pipeline_brut' => 20_000_000,
            'pipeline_pondere' => 15_000_000,
            'statut' => 'securise',
            'calcule_at' => now(),
        ]);

        $reponse = $this->requeteAvec($this->dgFiliale)->get('/api/v1/pilotage/exports/suivi-mensuel');

        $reponse->assertOk();
        $lignes = $this->lignesDuClasseur($reponse);
        $this->assertCount(2, $lignes);
        $this->assertSame(10_000_000, $lignes[1][1]);
        $this->assertSame('securise', $lignes[1][8]);

        $this->assertJournalExport('suivi-mensuel', 1);
        $this->assertClasseurSain($this->contenuTextuelDuClasseur($reponse));
    }

    public function test_suivi_mensuel_cloisonnement_par_filiale(): void
    {
        $autreFiliale = Filiale::factory()->for($this->groupe)->create();
        $autreJeu = $this->jeuActif($autreFiliale);
        SuiviPeriode::query()->create([
            'filiale_id' => $autreFiliale->getKey(),
            'jeu_id' => $autreJeu->getKey(),
            'mois' => now()->startOfMonth()->toDateString(),
            'ca_signe' => 1,
            'affaires' => 0,
            'offres_emises' => 0,
            'rdv_effectues' => 0,
            'pistes_qualifiees' => 0,
            'pipeline_brut' => 0,
            'pipeline_pondere' => 0,
            'statut' => 'securise',
            'calcule_at' => now(),
        ]);

        $jeu = $this->jeuActif($this->filiale);
        SuiviPeriode::query()->create([
            'filiale_id' => $this->filiale->getKey(),
            'jeu_id' => $jeu->getKey(),
            'mois' => now()->startOfMonth()->toDateString(),
            'ca_signe' => 2,
            'affaires' => 0,
            'offres_emises' => 0,
            'rdv_effectues' => 0,
            'pistes_qualifiees' => 0,
            'pipeline_brut' => 0,
            'pipeline_pondere' => 0,
            'statut' => 'securise',
            'calcule_at' => now(),
        ]);

        $reponse = $this->requeteAvec($this->dgFiliale)->get('/api/v1/pilotage/exports/suivi-mensuel');

        $this->assertCount(2, $this->lignesDuClasseur($reponse));
    }

    /**
     * MEME MOTIF QUE test_cascade_refus_par_role() ci-dessus.
     */
    public function test_suivi_mensuel_refus_par_role(): void
    {
        $this->jeuActif($this->filiale);

        $this->requeteAvec($this->commercial)->get('/api/v1/pilotage/exports/suivi-mensuel')->assertStatus(403);
    }

    public function test_suivi_mensuel_module_inactif_rend_404(): void
    {
        $this->jeuActif($this->filiale);
        ModuleFiliale::query()->where('filiale_id', $this->filiale->getKey())->update(['actif' => false]);

        $this->requeteAvec($this->dgFiliale)->get('/api/v1/pilotage/exports/suivi-mensuel')->assertStatus(404);
    }

    /**
     * ARCHI-L7 standards.exports.plafond_de_lignes — INSERTION GROUPEE de
     * lignes de pipeline (chaque piste = une ligne d'entree_pipeline), au-
     * dela du plafond de 10 000.
     */
    public function test_pipeline_au_dela_du_plafond_rend_422_sans_octet_streame(): void
    {
        $ligneOffre = $this->ligneOffre($this->filiale);
        [$bareme, $etape] = $this->baremeDe($this->filiale, $this->commercial);
        $tiers = Tiers::factory()->for($this->filiale, 'filiale')->create();

        $maintenant = now();
        $lignesPiste = [];
        for ($i = 0; $i < 10_001; $i++) {
            $lignesPiste[] = [
                'filiale_id' => $this->filiale->getKey(),
                'tiers_id' => $tiers->getKey(),
                'intitule' => 'Piste en masse '.$i,
                'statut' => 'en_cours',
                'concurrence' => 'inconnu',
                'porteur_id' => $this->commercial->getKey(),
                'archive' => false,
                'created_at' => $maintenant,
                'updated_at' => $maintenant,
            ];
        }

        foreach (array_chunk($lignesPiste, 1000) as $lot) {
            DB::table('core_piste')->insert($lot);
        }

        $idsPistes = DB::table('core_piste')->where('filiale_id', $this->filiale->getKey())->pluck('id');
        $lignesEntree = $idsPistes->map(fn (int $id): array => [
            'filiale_id' => $this->filiale->getKey(),
            'piste_id' => $id,
            'ligne_offre_id' => $ligneOffre->getKey(),
            'date_entree' => $maintenant->toDateString(),
            'bareme_id' => $bareme->getKey(),
            'etape_bareme_id' => $etape->getKey(),
            'concurrence_a_entree' => 'inconnu',
            'probabilite_base' => '0.2500',
            'plafond' => '0.9000',
            'auteur_id' => $this->commercial->getKey(),
            'montant_estime' => 1_000_000,
            'created_at' => $maintenant,
            'updated_at' => $maintenant,
        ])->all();

        foreach (array_chunk($lignesEntree, 1000) as $lot) {
            DB::table('pilotage_entree_pipeline')->insert($lot);
        }

        $reponse = $this->requeteAvec($this->commercial)->get('/api/v1/pilotage/exports/pipeline');

        $reponse->assertStatus(422);
        $reponse->assertJsonPath('code', 'export_trop_volumineux');
        $this->assertNotSame(self::CONTENT_TYPE, $reponse->headers->get('Content-Type'));
        $this->assertSame(
            0,
            JournalAudit::query()->where('action', 'export')->where('objet_type', 'pipeline')->count()
        );
    }
}
