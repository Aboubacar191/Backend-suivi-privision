<?php

namespace Tests\Feature\Pilotage;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Groupe;
use Modules\Core\Models\ModuleFiliale;
use Modules\Core\Models\Utilisateur;
use Modules\Pilotage\Models\BaremeEntree;
use Modules\Pilotage\Models\GrilleScoring;
use Modules\Pilotage\Models\JeuHypotheses;
use Tests\Support\CreeLesRoles;
use Tests\TestCase;

/**
 * Audit Pilotage du 2026-12-10 (M-06) — couche HTTP des quatre routes qui
 * n'avaient aucun test : POST /pilotage/baremes/entree, POST
 * /pilotage/baremes/scoring, POST /pilotage/baremes/{id}/activer, GET
 * /pilotage/tableaux-de-bord/direction/pdf. Couvre aussi, en verrou de
 * regression :
 *  - M-01 : l'aller-retour d'une probabilite a quatre decimales exactes
 *    (le bug vivait cote front, pas ici, mais rien n'empechait un futur
 *    arrondi cote serveur de passer inapercu sans ce test) ;
 *  - M-07 : la traduction du conflit de version (uq_bareme_entree_version /
 *    uq_grille_scoring_version) en 409 'version_concurrente', simulee de
 *    facon deterministe par un ecouteur Eloquent qui insere la ligne
 *    concurrente juste avant l'ecriture de ce test — memes garanties qu'une
 *    vraie course, sans en avoir besoin.
 */
class BaremesHttpTest extends TestCase
{
    use CreeLesRoles;
    use RefreshDatabase;

    private Groupe $groupe;

    private Filiale $filialeA;

    protected function setUp(): void
    {
        parent::setUp();

        $this->creeLesRoles();

        $this->groupe = Groupe::factory()->create();
        $this->filialeA = Filiale::factory()->for($this->groupe)->create();

        ModuleFiliale::query()->create(['filiale_id' => $this->filialeA->getKey(), 'module' => 'pilotage', 'actif' => true]);
    }

    private function jeton(Utilisateur $utilisateur): string
    {
        return $utilisateur->createToken('api')->plainTextToken;
    }

    /**
     * X-Filiale-Id est TOUJOURS pose sur filialeA : un role mono-filiale
     * l'ignore (M-05, CA-16, l'en-tete est ignore « meme forge »), un role
     * multi-filiale (dirigeant_groupe/admin_groupe, filiale_id NULL) en a
     * besoin pour que ModuleActif resolve seulement une filiale.
     */
    private function requeteAvec(Utilisateur $utilisateur): static
    {
        Auth::forgetGuards();

        return $this->withHeader('Authorization', 'Bearer '.$this->jeton($utilisateur))
            ->withHeader('X-Filiale-Id', (string) $this->filialeA->getKey());
    }

    private function utilisateur(string $role): Utilisateur
    {
        if (in_array($role, ['dirigeant_groupe', 'admin_groupe'], true)) {
            $utilisateur = Utilisateur::factory()->compteGroupe()->create();
        } else {
            $utilisateur = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        }

        $utilisateur->assignRole($role);

        return $utilisateur;
    }

    /**
     * @return array<string, mixed>
     */
    private function etapesValides(): array
    {
        return [
            'etapes' => [
                ['rang' => 1, 'libelle' => 'Qualification', 'proba_avec_concurrence' => '0.0500', 'proba_sans_concurrence' => '0.0500'],
                ['rang' => 2, 'libelle' => 'Negociation', 'proba_avec_concurrence' => '0.9000', 'proba_sans_concurrence' => '0.9000'],
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function criteresValides(): array
    {
        return [
            'criteres' => [
                [
                    'libelle' => 'Acces au spectre de decision',
                    'ordre' => 1,
                    'options' => [
                        ['libelle' => 'Aucun', 'points' => 0, 'ordre' => 1],
                        ['libelle' => 'Direct', 'points' => 100, 'ordre' => 2],
                    ],
                ],
            ],
        ];
    }

    // -----------------------------------------------------------------
    // POST /pilotage/baremes/entree — roles habilites.
    // -----------------------------------------------------------------

    public function test_post_bareme_entree_est_accepte_pour_responsable_commercial_et_dg_filiale(): void
    {
        foreach (['responsable_commercial', 'dg_filiale'] as $role) {
            $reponse = $this->requeteAvec($this->utilisateur($role))
                ->postJson('/api/v1/pilotage/baremes/entree', $this->etapesValides());

            $reponse->assertStatus(201);
            $reponse->assertJsonPath('statut', 'brouillon');
        }
    }

    public function test_post_bareme_entree_refuse_les_roles_non_habilites(): void
    {
        foreach (['commercial', 'dirigeant_groupe', 'admin_groupe'] as $role) {
            $reponse = $this->requeteAvec($this->utilisateur($role))
                ->postJson('/api/v1/pilotage/baremes/entree', $this->etapesValides());

            $reponse->assertStatus(403);
        }
    }

    public function test_post_bareme_entree_refuse_filiale_id_fourni_en_422_de_forme(): void
    {
        $donnees = $this->etapesValides();
        $donnees['filiale_id'] = $this->filialeA->getKey();

        $reponse = $this->requeteAvec($this->utilisateur('dg_filiale'))
            ->postJson('/api/v1/pilotage/baremes/entree', $donnees);

        $reponse->assertStatus(422);
        $this->assertArrayNotHasKey('code', $reponse->json());
    }

    public function test_post_bareme_entree_refuse_une_probabilite_hors_bornes_en_422(): void
    {
        $donnees = $this->etapesValides();
        $donnees['etapes'][0]['proba_avec_concurrence'] = '0.0050';

        $reponse = $this->requeteAvec($this->utilisateur('dg_filiale'))
            ->postJson('/api/v1/pilotage/baremes/entree', $donnees);

        $reponse->assertStatus(422);
    }

    /**
     * M-01 (audit Pilotage du 2026-12-10) — le bug vivait dans la conversion
     * du front, mais ce verrou cote serveur garantit que decimal(5,4) rend
     * bien la chaine EXACTE qu'on lui a confiee, au dix-millieme, jamais
     * arrondie au pourcent entier.
     */
    public function test_lecriture_du_bareme_entree_preserve_la_probabilite_au_dix_millieme_exact(): void
    {
        $donnees = $this->etapesValides();
        $donnees['etapes'][0]['proba_avec_concurrence'] = '0.1550';
        $donnees['etapes'][0]['proba_sans_concurrence'] = '0.1550';

        $reponse = $this->requeteAvec($this->utilisateur('dg_filiale'))
            ->postJson('/api/v1/pilotage/baremes/entree', $donnees);

        $reponse->assertStatus(201);
        $reponse->assertJsonPath('etapes.0.proba_avec_concurrence', '0.1550');
        $this->assertStringContainsString('"proba_avec_concurrence":"0.1550"', $reponse->getContent());
    }

    /**
     * M-07 — la course TOCTOU entre le calcul de MAX(version)+1 et l'ecriture
     * est simulee en interceptant l'evenement 'creating' du modele : juste
     * avant que CETTE requete n'ecrive la version qu'elle a calculee, on
     * insere, comme le ferait un second processus concurrent, UNE AUTRE
     * ligne portant exactement le meme (filiale_id, version) — deterministe,
     * sans dependre d'un vrai parallelisme.
     */
    public function test_deux_creations_simultanees_de_brouillon_de_bareme_rendent_409_jamais_500(): void
    {
        $dejaIntercepte = false;

        BaremeEntree::creating(function (BaremeEntree $bareme) use (&$dejaIntercepte): void {
            if ($dejaIntercepte) {
                return;
            }

            $dejaIntercepte = true;

            BaremeEntree::query()->create([
                'filiale_id' => $bareme->filiale_id,
                'auteur_id' => $bareme->auteur_id,
                'version' => $bareme->version,
                'statut' => 'brouillon',
                'created_by' => $bareme->auteur_id,
                'updated_by' => $bareme->auteur_id,
            ]);
        });

        $reponse = $this->requeteAvec($this->utilisateur('dg_filiale'))
            ->postJson('/api/v1/pilotage/baremes/entree', $this->etapesValides());

        $reponse->assertStatus(409);
        $reponse->assertJsonPath('code', 'version_concurrente');
    }

    // -----------------------------------------------------------------
    // POST /pilotage/baremes/scoring — memes axes que entree.
    // -----------------------------------------------------------------

    public function test_post_grille_scoring_est_accepte_pour_responsable_commercial_et_dg_filiale(): void
    {
        foreach (['responsable_commercial', 'dg_filiale'] as $role) {
            $reponse = $this->requeteAvec($this->utilisateur($role))
                ->postJson('/api/v1/pilotage/baremes/scoring', $this->criteresValides());

            $reponse->assertStatus(201);
        }
    }

    public function test_post_grille_scoring_refuse_les_roles_non_habilites(): void
    {
        foreach (['commercial', 'dirigeant_groupe', 'admin_groupe'] as $role) {
            $reponse = $this->requeteAvec($this->utilisateur($role))
                ->postJson('/api/v1/pilotage/baremes/scoring', $this->criteresValides());

            $reponse->assertStatus(403);
        }
    }

    public function test_post_grille_scoring_refuse_filiale_id_fourni_en_422_de_forme(): void
    {
        $donnees = $this->criteresValides();
        $donnees['filiale_id'] = $this->filialeA->getKey();

        $reponse = $this->requeteAvec($this->utilisateur('dg_filiale'))
            ->postJson('/api/v1/pilotage/baremes/scoring', $donnees);

        $reponse->assertStatus(422);
        $this->assertArrayNotHasKey('code', $reponse->json());
    }

    public function test_deux_creations_simultanees_de_brouillon_de_grille_rendent_409_jamais_500(): void
    {
        $dejaIntercepte = false;

        GrilleScoring::creating(function (GrilleScoring $grille) use (&$dejaIntercepte): void {
            if ($dejaIntercepte) {
                return;
            }

            $dejaIntercepte = true;

            GrilleScoring::query()->create([
                'filiale_id' => $grille->filiale_id,
                'auteur_id' => $grille->auteur_id,
                'version' => $grille->version,
                'score_min' => 0,
                'statut' => 'brouillon',
                'created_by' => $grille->auteur_id,
                'updated_by' => $grille->auteur_id,
            ]);
        });

        $reponse = $this->requeteAvec($this->utilisateur('dg_filiale'))
            ->postJson('/api/v1/pilotage/baremes/scoring', $this->criteresValides());

        $reponse->assertStatus(409);
        $reponse->assertJsonPath('code', 'version_concurrente');
    }

    // -----------------------------------------------------------------
    // POST /pilotage/baremes/{id}/activer?type=entree|scoring.
    // -----------------------------------------------------------------

    public function test_activer_bareme_entree_est_reserve_a_responsable_commercial_et_dg_filiale(): void
    {
        $createur = $this->utilisateur('dg_filiale');
        $brouillon = $this->requeteAvec($createur)
            ->postJson('/api/v1/pilotage/baremes/entree', $this->etapesValides())
            ->json();

        $commercial = $this->utilisateur('commercial');
        $this->requeteAvec($commercial)
            ->postJson("/api/v1/pilotage/baremes/{$brouillon['id']}/activer?type=entree")
            ->assertStatus(403);

        $reponse = $this->requeteAvec($createur)
            ->postJson("/api/v1/pilotage/baremes/{$brouillon['id']}/activer?type=entree");

        $reponse->assertOk();
        $reponse->assertJsonPath('statut', 'actif');
    }

    public function test_activer_grille_scoring_refuse_une_somme_de_maxima_differente_de_100_en_422(): void
    {
        $createur = $this->utilisateur('dg_filiale');

        $donnees = $this->criteresValides();
        $donnees['criteres'][0]['options'][1]['points'] = 40; // somme des maxima = 40, pas 100.

        $brouillon = $this->requeteAvec($createur)
            ->postJson('/api/v1/pilotage/baremes/scoring', $donnees)
            ->json();

        $reponse = $this->requeteAvec($createur)
            ->postJson("/api/v1/pilotage/baremes/{$brouillon['id']}/activer?type=scoring");

        $reponse->assertStatus(422);
        $reponse->assertJsonPath('code', 'somme_maxima_invalide');
    }

    // -----------------------------------------------------------------
    // GET /pilotage/tableaux-de-bord/direction/pdf.
    // -----------------------------------------------------------------

    public function test_direction_pdf_est_reserve_a_dg_filiale_et_dirigeant_groupe(): void
    {
        $responsable = $this->utilisateur('responsable_commercial');

        $this->requeteAvec($responsable)
            ->getJson('/api/v1/pilotage/tableaux-de-bord/direction/pdf')
            ->assertStatus(403);
    }

    public function test_direction_pdf_rend_un_document_pdf_pour_dg_filiale(): void
    {
        $dg = $this->utilisateur('dg_filiale');

        JeuHypotheses::factory()->actif()->create(['filiale_id' => $this->filialeA->getKey()]);

        $reponse = $this->requeteAvec($dg)->get('/api/v1/pilotage/tableaux-de-bord/direction/pdf');

        $reponse->assertOk();
        $reponse->assertHeader('Content-Type', 'application/pdf');
    }
}
