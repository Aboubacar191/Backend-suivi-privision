<?php

namespace Tests\Feature\Pilotage\Policies;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Groupe;
use Modules\Core\Models\PerimetreSupervision;
use Modules\Core\Models\Piste;
use Modules\Core\Models\Tiers;
use Modules\Core\Models\Utilisateur;
use Modules\Pilotage\Models\BaremeEntree;
use Modules\Pilotage\Models\EntreePipeline;
use Modules\Pilotage\Models\EtapeBareme;
use Modules\Pilotage\Models\Evaluation as EvaluationModele;
use Modules\Pilotage\Models\GrilleScoring;
use Modules\Pilotage\Models\JeuHypotheses;
use Modules\Pilotage\Models\LigneOffre;
use Modules\Pilotage\Models\ProbabiliteHistorique;
use Modules\Pilotage\Policies\BaremeEntreePolicy;
use Modules\Pilotage\Policies\EntreePipelinePolicy;
use Modules\Pilotage\Policies\EvaluationPolicy;
use Modules\Pilotage\Policies\GrilleScoringPolicy;
use Modules\Pilotage\Policies\JeuHypothesesPolicy;
use Modules\Pilotage\Policies\LigneOffrePolicy;
use Modules\Pilotage\Policies\ProbabiliteHistoriquePolicy;
use Tests\Support\CreeLesRoles;
use Tests\TestCase;

/**
 * ARCHI-L5 § ADR-L5-07 — « Prouve-le par un test de cumul sur chaque
 * Policy. » RESERVE HONNETE d'ADR-L5-07 : tant que BUG-L1-15 n'est pas clos,
 * le test generique de monotonie (tests/Feature/Core/
 * MonotonieDesPoliciesCommercialesTest.php) reste hardcode aux Policies de
 * L2 et NE decouvre PAS les six de L5 par lui-meme — meme reserve que L3
 * (tests/Feature/Suivi/Policies/CumulRolesSuiviPolicyTest.php), dont ce
 * fichier reprend LE MEME scenario, applique aux six Policies de L5 : un
 * compte cumulant dg_filiale(A) ET dirigeant_groupe(supervise B, pas A) DOIT
 * voir un objet de la filiale B — la preuve exacte que BUG-L1-14 (un
 * `return` anticipe sur la branche mono-filiale empechait la branche
 * 'dirigeant_groupe' d'etre atteinte) est impossible sur ces six Policies :
 * leur corps est UNE SEULE INSTRUCTION RolesCumules::unAuMoins(), sans
 * aucun `return` anticipe ou il pourrait se loger.
 */
class CumulRolesPilotagePolicyTest extends TestCase
{
    use CreeLesRoles;
    use RefreshDatabase;

    private Utilisateur $cumule;

    private Filiale $filialeA;

    private Filiale $filialeB;

    protected function setUp(): void
    {
        parent::setUp();

        $this->creeLesRoles();

        $groupe = Groupe::factory()->create();
        $this->filialeA = Filiale::factory()->for($groupe)->create();
        $this->filialeB = Filiale::factory()->for($groupe)->create();

        $admin = Utilisateur::factory()->compteGroupe()->create();
        $admin->assignRole('admin_groupe');

        // dg_filiale sur A.
        $this->cumule = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $this->cumule->assignRole(['dg_filiale', 'dirigeant_groupe']);

        // dirigeant_groupe : supervise B (et SEULEMENT B), pas A. C'est ce
        // qui rend le cas discriminant : sans la branche 'dirigeant_groupe'
        // atteinte, rien dans le role 'dg_filiale' (limite a A) ne
        // pourrait expliquer un octroi sur B.
        PerimetreSupervision::query()->create([
            'utilisateur_id' => $this->cumule->getKey(),
            'filiale_id' => $this->filialeB->getKey(),
            'attribue_par' => $admin->getKey(),
            'attribue_at' => now(),
        ]);
    }

    public function test_cumul_dg_filiale_et_dirigeant_groupe_voit_la_ligne_offre_de_la_filiale_supervisee(): void
    {
        $ligneOffre = LigneOffre::query()->create([
            'filiale_id' => $this->filialeB->getKey(),
            'libelle' => 'Etudes',
        ]);

        $this->assertTrue(
            (new LigneOffrePolicy)->view($this->cumule, $ligneOffre),
            'dg_filiale(A) + dirigeant_groupe(supervise B) doit voir la ligne d\'offre de B.'
        );
    }

    public function test_cumul_dg_filiale_et_dirigeant_groupe_voit_le_bareme_de_la_filiale_supervisee(): void
    {
        $bareme = BaremeEntree::query()->create([
            'filiale_id' => $this->filialeB->getKey(),
            'auteur_id' => $this->cumule->getKey(),
            'version' => 1,
            'statut' => 'brouillon',
        ]);

        $this->assertTrue(
            (new BaremeEntreePolicy)->view($this->cumule, $bareme),
            'dg_filiale(A) + dirigeant_groupe(supervise B) doit voir le bareme de B.'
        );
    }

    public function test_cumul_dg_filiale_et_dirigeant_groupe_voit_la_grille_de_la_filiale_supervisee(): void
    {
        $grille = GrilleScoring::query()->create([
            'filiale_id' => $this->filialeB->getKey(),
            'auteur_id' => $this->cumule->getKey(),
            'version' => 1,
            'score_min' => 0,
            'statut' => 'brouillon',
        ]);

        $this->assertTrue(
            (new GrilleScoringPolicy)->view($this->cumule, $grille),
            'dg_filiale(A) + dirigeant_groupe(supervise B) doit voir la grille de B.'
        );
    }

    public function test_cumul_dg_filiale_et_dirigeant_groupe_voit_lentree_pipeline_de_la_filiale_supervisee(): void
    {
        $entree = $this->creerEntreePipelinePourFilialeB();

        $this->assertTrue(
            (new EntreePipelinePolicy)->view($this->cumule, $entree),
            'dg_filiale(A) + dirigeant_groupe(supervise B) doit voir l\'entree au pipeline de B.'
        );
    }

    public function test_cumul_dg_filiale_et_dirigeant_groupe_voit_levaluation_de_la_filiale_supervisee(): void
    {
        $piste = $this->creerPistePourFilialeB();
        $grille = GrilleScoring::query()->create([
            'filiale_id' => $this->filialeB->getKey(),
            'auteur_id' => $this->cumule->getKey(),
            'version' => 1,
            'score_min' => 0,
            'statut' => 'actif',
            'date_effet' => '2026-01-01',
        ]);

        $evaluation = EvaluationModele::query()->create([
            'filiale_id' => $this->filialeB->getKey(),
            'piste_id' => $piste->getKey(),
            'grille_id' => $grille->getKey(),
            'auteur_id' => $this->cumule->getKey(),
            'date' => now(),
            'score' => 42,
        ]);

        $this->assertTrue(
            (new EvaluationPolicy)->view($this->cumule, $evaluation),
            'dg_filiale(A) + dirigeant_groupe(supervise B) doit voir l\'evaluation de B.'
        );
    }

    public function test_cumul_dg_filiale_et_dirigeant_groupe_voit_lhistorique_de_la_filiale_supervisee(): void
    {
        $piste = $this->creerPistePourFilialeB();

        $historique = ProbabiliteHistorique::query()->create([
            'filiale_id' => $this->filialeB->getKey(),
            'piste_id' => $piste->getKey(),
            'date' => now(),
            'probabilite' => '0.0500',
            'valeur_piste' => 1_000_000,
            'ca_pondere' => 50_000,
            'declencheur' => 'entree_pipeline',
        ]);

        $this->assertTrue(
            (new ProbabiliteHistoriquePolicy)->view($this->cumule, $historique),
            'dg_filiale(A) + dirigeant_groupe(supervise B) doit voir l\'historique de probabilite de B.'
        );
    }

    /**
     * ADR-L6-09 — meme scenario applique a la SEPTIEME Policy, celle de L6.
     * dg_filiale(A) + dirigeant_groupe(supervise B, pas A) doit voir le jeu
     * d'hypotheses de B : preuve que la branche 'dirigeant_groupe' est bien
     * atteinte, jamais court-circuitee par un retour anticipe sur la branche
     * 'dg_filiale' (BUG-L1-14).
     */
    public function test_cumul_dg_filiale_et_dirigeant_groupe_voit_le_jeu_dhypotheses_de_la_filiale_supervisee(): void
    {
        $jeu = JeuHypotheses::factory()->create(['filiale_id' => $this->filialeB->getKey()]);

        $this->assertTrue(
            (new JeuHypothesesPolicy)->view($this->cumule, $jeu),
            'dg_filiale(A) + dirigeant_groupe(supervise B) doit voir le jeu d\'hypotheses de B.'
        );
    }

    /**
     * MIROIR (DiscriminantSuiviPolicyTest) — admin_groupe SEUL (aucun autre
     * role porte, donc aucune autre branche du match qui pourrait accorder
     * l'acces) ne recoit RIEN : 'admin_groupe' => false est une branche du
     * match, elle ne court-circuite rien, mais elle n'accorde rien non plus
     * — la matrice CDC Pilocom § 9 porte un tiret sur les onze tables de
     * pilotage pour ce role.
     */
    public function test_admin_groupe_seul_ne_voit_aucune_ligne_offre(): void
    {
        $adminSeul = Utilisateur::factory()->compteGroupe()->create();
        $adminSeul->assignRole('admin_groupe');

        $ligneOffre = LigneOffre::query()->create([
            'filiale_id' => $this->filialeB->getKey(),
            'libelle' => 'Conseil',
        ]);

        $this->assertFalse(
            (new LigneOffrePolicy)->view($adminSeul, $ligneOffre),
            'admin_groupe porte un tiret : aucune donnee de pilotage.'
        );
    }

    public function test_admin_groupe_seul_ne_voit_aucun_jeu_dhypotheses(): void
    {
        $adminSeul = Utilisateur::factory()->compteGroupe()->create();
        $adminSeul->assignRole('admin_groupe');

        $jeu = JeuHypotheses::factory()->create(['filiale_id' => $this->filialeB->getKey()]);

        $this->assertFalse(
            (new JeuHypothesesPolicy)->view($adminSeul, $jeu),
            'admin_groupe porte un tiret sur « Hypotheses et objectifs » (matrice CDC Pilocom § 9).'
        );
    }

    private function creerPistePourFilialeB(): Piste
    {
        $tiers = Tiers::factory()->create(['filiale_id' => $this->filialeB->getKey()]);
        $porteur = Utilisateur::factory()->create(['filiale_id' => $this->filialeB->getKey()]);

        return Piste::factory()->create([
            'filiale_id' => $this->filialeB->getKey(),
            'tiers_id' => $tiers->getKey(),
            'porteur_id' => $porteur->getKey(),
            'statut' => 'en_cours',
        ]);
    }

    private function creerEntreePipelinePourFilialeB(): EntreePipeline
    {
        $piste = $this->creerPistePourFilialeB();

        $ligneOffre = LigneOffre::query()->create([
            'filiale_id' => $this->filialeB->getKey(),
            'libelle' => 'Formation',
        ]);

        $bareme = BaremeEntree::query()->create([
            'filiale_id' => $this->filialeB->getKey(),
            'auteur_id' => $this->cumule->getKey(),
            'version' => 1,
            'statut' => 'actif',
            'date_effet' => '2026-01-01',
        ]);

        $etape = EtapeBareme::query()->create([
            'filiale_id' => $this->filialeB->getKey(),
            'bareme_id' => $bareme->getKey(),
            'rang' => 1,
            'libelle' => 'Qualification',
            'proba_avec_concurrence' => '0.0500',
            'proba_sans_concurrence' => '0.0500',
        ]);

        return EntreePipeline::query()->create([
            'filiale_id' => $this->filialeB->getKey(),
            'piste_id' => $piste->getKey(),
            'ligne_offre_id' => $ligneOffre->getKey(),
            'date_entree' => '2026-09-18',
            'bareme_id' => $bareme->getKey(),
            'etape_bareme_id' => $etape->getKey(),
            'concurrence_a_entree' => 'non',
            'probabilite_base' => '0.0500',
            'plafond' => '0.9000',
            'auteur_id' => $this->cumule->getKey(),
            'montant_estime' => 1_000_000,
        ]);
    }
}
