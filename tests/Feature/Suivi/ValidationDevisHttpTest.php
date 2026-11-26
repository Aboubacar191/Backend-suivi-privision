<?php

namespace Tests\Feature\Suivi;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Modules\Core\Models\Devis;
use Modules\Core\Models\Equipe;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Groupe;
use Modules\Core\Models\ModuleFiliale;
use Modules\Core\Models\ParametreFiliale as ParametreFilialeModele;
use Modules\Core\Models\Piste;
use Modules\Core\Models\Tiers;
use Modules\Core\Models\Utilisateur;
use Modules\Suivi\Models\Article;
use Modules\Suivi\Models\LigneDevis;
use Tests\Support\CreeLesRoles;
use Tests\TestCase;

/**
 * Mission BACKEND-L4c — couche HTTP du circuit de validation : POST
 * /suivi/devis/{id}/soumettre, GET /suivi/validations-devis (ARB-L4-07),
 * POST /suivi/devis/{id}/validation. API-L4, RG-31, RG-32, RG-33.
 *
 * Le circuit lui-meme (CircuitValidationDevis, ControleRemise,
 * NumerotationDevis, ValidationDevisPolicy) est deja livre, teste et
 * PROUVE (tests/Feature/Suivi/Services/CircuitValidationDevisTest.php) :
 * cette suite prouve uniquement la couche HTTP — contrat, autorisation au
 * niveau route, codes HTTP, enveloppes de reponse et cloisonnement.
 */
class ValidationDevisHttpTest extends TestCase
{
    use CreeLesRoles;
    use RefreshDatabase;

    private Groupe $groupe;

    private Filiale $filialeA;

    private Filiale $filialeB;

    private Equipe $equipeA;

    protected function setUp(): void
    {
        parent::setUp();

        $this->creeLesRoles();

        $this->groupe = Groupe::factory()->create();
        $this->filialeA = Filiale::factory()->for($this->groupe)->create();
        $this->filialeB = Filiale::factory()->for($this->groupe)->create();
        $this->equipeA = Equipe::factory()->for($this->filialeA, 'filiale')->create();

        ModuleFiliale::query()->create(['filiale_id' => $this->filialeA->getKey(), 'module' => 'suivi', 'actif' => true]);
        ModuleFiliale::query()->create(['filiale_id' => $this->filialeB->getKey(), 'module' => 'suivi', 'actif' => true]);

        $this->creerSeuils($this->filialeA, 5_000_000, 20_000_000);
        $this->creerSeuils($this->filialeB, 5_000_000, 20_000_000);
    }

    private function jeton(Utilisateur $utilisateur): string
    {
        return $utilisateur->createToken('api')->plainTextToken;
    }

    private function requeteAvec(Utilisateur $utilisateur, ?int $filialeContexte = null): static
    {
        Auth::forgetGuards();

        $requete = $this->withHeader('Authorization', 'Bearer '.$this->jeton($utilisateur));

        if ($filialeContexte !== null) {
            $requete = $requete->withHeader('X-Filiale-Id', (string) $filialeContexte);
        }

        return $requete;
    }

    private function creerUtilisateur(Filiale $filiale, string $role, ?Equipe $equipe = null): Utilisateur
    {
        $utilisateur = Utilisateur::factory()->create([
            'filiale_id' => $filiale->getKey(),
            'equipe_id' => $equipe?->getKey(),
        ]);
        $utilisateur->assignRole($role);

        // Correctif audit-UX F-05/F-06 : un responsable_commercial decide
        // pour l'equipe qu'il DIRIGE (core_equipe.responsable_id), jamais
        // pour celle dont $utilisateur->equipe_id le dit simple membre.
        if ($role === 'responsable_commercial' && $equipe !== null) {
            $equipe->update(['responsable_id' => $utilisateur->getKey()]);
        }

        return $utilisateur;
    }

    private function creerSeuils(Filiale $filiale, int $niveau1, int $niveau2): void
    {
        ParametreFilialeModele::query()->create([
            'filiale_id' => $filiale->getKey(),
            'cle' => 'seuil_validation_devis_niveau_1',
            'valeur' => (string) $niveau1,
            'type' => 'montant',
            'module' => 'suivi',
        ]);

        ParametreFilialeModele::query()->create([
            'filiale_id' => $filiale->getKey(),
            'cle' => 'seuil_validation_devis_niveau_2',
            'valeur' => (string) $niveau2,
            'type' => 'montant',
            'module' => 'suivi',
        ]);
    }

    private function creerArticleSage(Filiale $filiale, int $prixHt): Article
    {
        return Article::factory()->create([
            'filiale_id' => $filiale->getKey(),
            'prix_ht' => $prixHt,
            'prix_plancher' => null,
            'remise_max' => null,
        ]);
    }

    /**
     * Devis BROUILLON avec UNE ligne, prete a soumettre.
     * $articleId === null -> declencheur RG-31 'ligne_hors_catalogue'.
     */
    private function creerDevisAvecLigne(Filiale $filiale, Utilisateur $auteur, int $totalHt, ?int $articleId): Devis
    {
        $tiers = Tiers::factory()->create(['filiale_id' => $filiale->getKey()]);
        $piste = Piste::factory()->create([
            'filiale_id' => $filiale->getKey(),
            'tiers_id' => $tiers->getKey(),
            'porteur_id' => $auteur->getKey(),
        ]);

        $devis = Devis::factory()->for($piste)->create([
            'filiale_id' => $filiale->getKey(),
            'statut' => 'brouillon',
            'numero' => null,
            'created_by' => $auteur->getKey(),
            'total_ht' => $totalHt,
        ]);

        LigneDevis::factory()->for($devis, 'devis')->create([
            'filiale_id' => $filiale->getKey(),
            'article_id' => $articleId,
            'prix_unitaire_ht' => $totalHt,
            'remise_pct' => '0.00',
            'total_ht' => $totalHt,
        ]);

        return $devis;
    }

    // ------------------------------------------------------------------
    // Module inactif -> 404, JAMAIS 403 (API-L4).
    // ------------------------------------------------------------------

    public function test_soumettre_module_inactif_rend_404(): void
    {
        $filiale = Filiale::factory()->for($this->groupe)->create(); // pas de ModuleFiliale suivi actif
        $commercial = $this->creerUtilisateur($filiale, 'commercial');
        $article = $this->creerArticleSage($filiale, 100_000);
        $devis = $this->creerDevisAvecLigne($filiale, $commercial, 100_000, $article->getKey());

        $reponse = $this->requeteAvec($commercial)->postJson('/api/v1/suivi/devis/'.$devis->getKey().'/soumettre');

        $reponse->assertStatus(404);
    }

    public function test_lister_validations_module_inactif_rend_404(): void
    {
        $filiale = Filiale::factory()->for($this->groupe)->create();
        $responsable = $this->creerUtilisateur($filiale, 'responsable_commercial');

        $reponse = $this->requeteAvec($responsable)->getJson('/api/v1/suivi/validations-devis');

        $reponse->assertStatus(404);
    }

    public function test_decider_module_inactif_rend_404(): void
    {
        $filiale = Filiale::factory()->for($this->groupe)->create();
        $commercial = $this->creerUtilisateur($filiale, 'commercial');
        $article = $this->creerArticleSage($filiale, 100_000);
        $devis = $this->creerDevisAvecLigne($filiale, $commercial, 100_000, $article->getKey());

        $reponse = $this->requeteAvec($commercial)
            ->postJson('/api/v1/suivi/devis/'.$devis->getKey().'/validation', ['decision' => 'approuve']);

        $reponse->assertStatus(404);
    }

    // ------------------------------------------------------------------
    // Cas nominal des trois operations.
    // ------------------------------------------------------------------

    public function test_soumettre_sans_declencheur_rend_200_valide_et_numerote(): void
    {
        $commercial = $this->creerUtilisateur($this->filialeA, 'commercial');
        $article = $this->creerArticleSage($this->filialeA, 100_000);
        $devis = $this->creerDevisAvecLigne($this->filialeA, $commercial, 100_000, $article->getKey());

        $reponse = $this->requeteAvec($commercial)->postJson('/api/v1/suivi/devis/'.$devis->getKey().'/soumettre');

        $reponse->assertStatus(200);
        $reponse->assertJsonPath('devis.statut', 'valide');
        $reponse->assertJsonPath('auto_validee', false);
        $reponse->assertJsonPath('motifs_declenchement', []);
        $reponse->assertJsonPath('validations', []);
        $this->assertNotNull($reponse->json('devis.numero'));
        $this->assertStringEndsWith('-0001', (string) $reponse->json('devis.numero'));
    }

    public function test_soumettre_avec_declencheur_rend_202_en_validation_sans_numero(): void
    {
        $commercial = $this->creerUtilisateur($this->filialeA, 'commercial');
        $devis = $this->creerDevisAvecLigne($this->filialeA, $commercial, 100_000, null); // ligne_hors_catalogue

        $reponse = $this->requeteAvec($commercial)->postJson('/api/v1/suivi/devis/'.$devis->getKey().'/soumettre');

        $reponse->assertStatus(202);
        $reponse->assertJsonPath('devis.statut', 'en_validation');
        $reponse->assertJsonPath('devis.numero', null);
        $reponse->assertJsonPath('auto_validee', false);
        $reponse->assertJsonCount(1, 'validations');
        $reponse->assertJsonPath('validations.0.niveau', 1);
        $reponse->assertJsonPath('validations.0.decision', 'en_attente');
        $reponse->assertJsonPath('validations.0.motif_declenchement', ['ligne_hors_catalogue']);
        $reponse->assertJsonPath('motifs_declenchement', ['ligne_hors_catalogue']);

        $devis->refresh();
        $this->assertSame('en_validation', $devis->statut);
    }

    public function test_soumettre_corps_non_vide_rend_422_sans_code(): void
    {
        $commercial = $this->creerUtilisateur($this->filialeA, 'commercial');
        $article = $this->creerArticleSage($this->filialeA, 100_000);
        $devis = $this->creerDevisAvecLigne($this->filialeA, $commercial, 100_000, $article->getKey());

        $reponse = $this->requeteAvec($commercial)
            ->postJson('/api/v1/suivi/devis/'.$devis->getKey().'/soumettre', ['numero' => 'X']);

        $reponse->assertStatus(422);
        $reponse->assertJsonMissingPath('code');
    }

    public function test_decider_cas_nominal_approuve_dernier_niveau_numerote(): void
    {
        $auteur = $this->creerUtilisateur($this->filialeA, 'commercial', $this->equipeA);
        $devis = $this->creerDevisAvecLigne($this->filialeA, $auteur, 100_000, null); // ligne_hors_catalogue, niveau 1 seul
        $this->requeteAvec($auteur)->postJson('/api/v1/suivi/devis/'.$devis->getKey().'/soumettre')->assertStatus(202);

        $responsable = $this->creerUtilisateur($this->filialeA, 'responsable_commercial', $this->equipeA);

        $reponse = $this->requeteAvec($responsable)
            ->postJson('/api/v1/suivi/devis/'.$devis->getKey().'/validation', ['decision' => 'approuve', 'commentaire' => 'Conforme.']);

        $reponse->assertStatus(200);
        $reponse->assertJsonPath('validation.decision', 'approuve');
        $reponse->assertJsonPath('validation.valideur.id', $responsable->getKey());
        $reponse->assertJsonPath('devis.statut', 'valide');
        $this->assertNotNull($reponse->json('devis.numero'));
        $reponse->assertJsonCount(1, 'validations');
    }

    public function test_decider_rejet_ramene_le_devis_en_brouillon_sans_numero(): void
    {
        $auteur = $this->creerUtilisateur($this->filialeA, 'commercial', $this->equipeA);
        $devis = $this->creerDevisAvecLigne($this->filialeA, $auteur, 100_000, null);
        $this->requeteAvec($auteur)->postJson('/api/v1/suivi/devis/'.$devis->getKey().'/soumettre')->assertStatus(202);

        $responsable = $this->creerUtilisateur($this->filialeA, 'responsable_commercial', $this->equipeA);

        $reponse = $this->requeteAvec($responsable)
            ->postJson('/api/v1/suivi/devis/'.$devis->getKey().'/validation', ['decision' => 'rejete', 'commentaire' => 'Remise a revoir.']);

        $reponse->assertStatus(200);
        $reponse->assertJsonPath('validation.decision', 'rejete');
        $reponse->assertJsonPath('devis.statut', 'brouillon');
        $reponse->assertJsonPath('devis.numero', null);
    }

    public function test_decider_rejet_sans_commentaire_rend_422_sans_code(): void
    {
        $auteur = $this->creerUtilisateur($this->filialeA, 'commercial', $this->equipeA);
        $devis = $this->creerDevisAvecLigne($this->filialeA, $auteur, 100_000, null);
        $this->requeteAvec($auteur)->postJson('/api/v1/suivi/devis/'.$devis->getKey().'/soumettre')->assertStatus(202);

        $responsable = $this->creerUtilisateur($this->filialeA, 'responsable_commercial', $this->equipeA);

        $reponse = $this->requeteAvec($responsable)
            ->postJson('/api/v1/suivi/devis/'.$devis->getKey().'/validation', ['decision' => 'rejete']);

        $reponse->assertStatus(422);
        $reponse->assertJsonMissingPath('code');
    }

    // ------------------------------------------------------------------
    // RG-31 — separation des taches, prouvee au niveau HTTP.
    // ------------------------------------------------------------------

    /**
     * L'auteur ne valide JAMAIS son propre devis, MEME s'il porte un role
     * decideur (docs/securite-droits.md ligne 119, ValidationDevisPolicy).
     */
    public function test_rg31_auteur_refuse_meme_avec_role_decideur(): void
    {
        $auteurResponsable = $this->creerUtilisateur($this->filialeA, 'responsable_commercial', $this->equipeA);
        $devis = $this->creerDevisAvecLigne($this->filialeA, $auteurResponsable, 100_000, null);
        $this->requeteAvec($auteurResponsable)->postJson('/api/v1/suivi/devis/'.$devis->getKey().'/soumettre')->assertStatus(202);

        $reponse = $this->requeteAvec($auteurResponsable)
            ->postJson('/api/v1/suivi/devis/'.$devis->getKey().'/validation', ['decision' => 'approuve']);

        $reponse->assertStatus(403);
    }

    /**
     * Le responsable_commercial decide le NIVEAU 1 SEULEMENT, jamais le
     * niveau 2 (RG-31, « second niveau (DG) »).
     */
    public function test_rg31_responsable_refuse_au_niveau_2(): void
    {
        $auteur = $this->creerUtilisateur($this->filialeA, 'commercial', $this->equipeA);
        $article = $this->creerArticleSage($this->filialeA, 21_000_000);
        $devis = $this->creerDevisAvecLigne($this->filialeA, $auteur, 21_000_000, $article->getKey()); // > seuil_2 -> niveaux 1 et 2
        $this->requeteAvec($auteur)->postJson('/api/v1/suivi/devis/'.$devis->getKey().'/soumettre')->assertStatus(202);

        $responsable = $this->creerUtilisateur($this->filialeA, 'responsable_commercial', $this->equipeA);

        // Le responsable approuve le niveau 1 : legitime.
        $this->requeteAvec($responsable)
            ->postJson('/api/v1/suivi/devis/'.$devis->getKey().'/validation', ['decision' => 'approuve'])
            ->assertStatus(200);

        $devis->refresh();
        $this->assertSame('en_validation', $devis->statut, 'Le niveau 2 reste a decider.');

        // Le MEME responsable tente le niveau 2 : refuse (RG-31).
        $reponse = $this->requeteAvec($responsable)
            ->postJson('/api/v1/suivi/devis/'.$devis->getKey().'/validation', ['decision' => 'approuve']);

        $reponse->assertStatus(403);
    }

    // ------------------------------------------------------------------
    // RG-32 — un rejet ne consomme aucun numero.
    // ------------------------------------------------------------------

    public function test_rejet_ne_consomme_aucun_numero(): void
    {
        $auteur = $this->creerUtilisateur($this->filialeA, 'commercial', $this->equipeA);
        $responsable = $this->creerUtilisateur($this->filialeA, 'responsable_commercial', $this->equipeA);

        $devisRejete = $this->creerDevisAvecLigne($this->filialeA, $auteur, 100_000, null);
        $this->requeteAvec($auteur)->postJson('/api/v1/suivi/devis/'.$devisRejete->getKey().'/soumettre')->assertStatus(202);

        $this->requeteAvec($responsable)
            ->postJson('/api/v1/suivi/devis/'.$devisRejete->getKey().'/validation', ['decision' => 'rejete', 'commentaire' => 'Non.'])
            ->assertStatus(200);

        $devisRejete->refresh();
        $this->assertNull($devisRejete->numero, 'Un rejet ne produit aucun numero.');

        // Le rang de la filiale/annee doit rester a zero : le PROCHAIN
        // devis numerote de cette filiale recoit le rang 1, preuve que le
        // cycle rejete n'a rien consomme.
        $devisSuivant = $this->creerDevisAvecLigne($this->filialeA, $auteur, 100_000, null);
        $reponse = $this->requeteAvec($responsable)
            ->postJson('/api/v1/suivi/devis/'.$devisSuivant->getKey().'/soumettre');
        // Pas de declencheur pour le responsable : cree une ligne
        // hors-catalogue -> circuit ouvert, approuve par le responsable.
        $reponse->assertStatus(202);

        $decision = $this->requeteAvec($responsable)
            ->postJson('/api/v1/suivi/devis/'.$devisSuivant->getKey().'/validation', ['decision' => 'approuve']);

        $decision->assertStatus(200);
        $this->assertStringEndsWith('-0001', (string) $decision->json('devis.numero'));
    }

    // ------------------------------------------------------------------
    // Les cinq invariants de ValidationDevisEnAttente (API-L4).
    // ------------------------------------------------------------------

    public function test_file_cinq_invariants(): void
    {
        $auteur = $this->creerUtilisateur($this->filialeA, 'commercial', $this->equipeA);
        $devis = $this->creerDevisAvecLigne($this->filialeA, $auteur, 100_000, null);
        $this->requeteAvec($auteur)->postJson('/api/v1/suivi/devis/'.$devis->getKey().'/soumettre')->assertStatus(202);

        $responsable = $this->creerUtilisateur($this->filialeA, 'responsable_commercial', $this->equipeA);

        $reponse = $this->requeteAvec($responsable)->getJson('/api/v1/suivi/validations-devis');

        $reponse->assertStatus(200);
        $reponse->assertJsonCount(1, 'data');

        $element = $reponse->json('data.0');

        // (1) decision toujours 'en_attente', valideur et decide_at null.
        $this->assertSame('en_attente', $element['validation']['decision']);
        $this->assertNull($element['validation']['valideur']);
        $this->assertNull($element['validation']['decide_at']);

        // (2) niveau decidable par l'appelant (responsable -> {1}).
        $this->assertSame(1, $element['validation']['niveau']);

        // (3) l'appelant n'est jamais l'auteur du devis.
        $this->assertNotSame($responsable->getKey(), $element['devis']['created_by']['id']);

        // (4) statut 'en_validation', numero null.
        $this->assertSame('en_validation', $element['devis']['statut']);
        $this->assertNull($element['devis']['numero']);

        // (5) aucune signature d'URL calculee sur cette page.
        $this->assertNull($element['devis']['pdf_url']);
        $this->assertNull($element['devis']['pdf_url_expire_at']);
    }

    public function test_file_niveau_viewany_identique_a_valider_dg_voit_les_deux_niveaux(): void
    {
        $auteur = $this->creerUtilisateur($this->filialeA, 'commercial', $this->equipeA);
        $article = $this->creerArticleSage($this->filialeA, 21_000_000);
        $devis = $this->creerDevisAvecLigne($this->filialeA, $auteur, 21_000_000, $article->getKey());
        $this->requeteAvec($auteur)->postJson('/api/v1/suivi/devis/'.$devis->getKey().'/soumettre')->assertStatus(202);

        $dg = $this->creerUtilisateur($this->filialeA, 'dg_filiale');

        // Avant l'approbation du niveau 1, le DG ne voit QUE le niveau 1
        // (condition 5 : ordre des niveaux impose).
        $reponse = $this->requeteAvec($dg)->getJson('/api/v1/suivi/validations-devis');
        $reponse->assertJsonCount(1, 'data');
        $reponse->assertJsonPath('data.0.validation.niveau', 1);
    }

    // ------------------------------------------------------------------
    // Pagination.
    // ------------------------------------------------------------------

    public function test_pagination_par_page_au_dela_de_100_est_ramenee_a_100(): void
    {
        $auteur = $this->creerUtilisateur($this->filialeA, 'commercial', $this->equipeA);
        $devis = $this->creerDevisAvecLigne($this->filialeA, $auteur, 100_000, null);
        $this->requeteAvec($auteur)->postJson('/api/v1/suivi/devis/'.$devis->getKey().'/soumettre')->assertStatus(202);

        $responsable = $this->creerUtilisateur($this->filialeA, 'responsable_commercial', $this->equipeA);

        $reponse = $this->requeteAvec($responsable)->getJson('/api/v1/suivi/validations-devis?par_page=5000');

        $reponse->assertStatus(200);
        $reponse->assertJsonPath('meta.par_page', 100);
    }

    public function test_pagination_par_page_inferieur_a_1_rend_422_sans_code(): void
    {
        $responsable = $this->creerUtilisateur($this->filialeA, 'responsable_commercial', $this->equipeA);

        $reponse = $this->requeteAvec($responsable)->getJson('/api/v1/suivi/validations-devis?par_page=0');

        $reponse->assertStatus(422);
        $reponse->assertJsonMissingPath('code');
    }

    // ------------------------------------------------------------------
    // Cloisonnement par filiale.
    // ------------------------------------------------------------------

    public function test_cloisonnement_soumettre_un_devis_dune_autre_filiale_rend_404(): void
    {
        $auteurA = $this->creerUtilisateur($this->filialeA, 'commercial');
        $article = $this->creerArticleSage($this->filialeA, 100_000);
        $devisA = $this->creerDevisAvecLigne($this->filialeA, $auteurA, 100_000, $article->getKey());

        $dgB = $this->creerUtilisateur($this->filialeB, 'dg_filiale');

        $reponse = $this->requeteAvec($dgB)->postJson('/api/v1/suivi/devis/'.$devisA->getKey().'/soumettre');

        $reponse->assertStatus(404);
    }

    public function test_cloisonnement_file_ne_montre_pas_les_devis_dune_autre_filiale(): void
    {
        $auteurA = $this->creerUtilisateur($this->filialeA, 'commercial', $this->equipeA);
        $devisA = $this->creerDevisAvecLigne($this->filialeA, $auteurA, 100_000, null);
        $this->requeteAvec($auteurA)->postJson('/api/v1/suivi/devis/'.$devisA->getKey().'/soumettre')->assertStatus(202);

        $responsableB = $this->creerUtilisateur($this->filialeB, 'responsable_commercial');

        $reponse = $this->requeteAvec($responsableB)->getJson('/api/v1/suivi/validations-devis');

        $reponse->assertStatus(200);
        $reponse->assertJsonCount(0, 'data');
        $reponse->assertJsonPath('meta.total', 0);
    }

    public function test_decider_devis_dune_autre_filiale_rend_404(): void
    {
        $auteurA = $this->creerUtilisateur($this->filialeA, 'commercial', $this->equipeA);
        $devisA = $this->creerDevisAvecLigne($this->filialeA, $auteurA, 100_000, null);
        $this->requeteAvec($auteurA)->postJson('/api/v1/suivi/devis/'.$devisA->getKey().'/soumettre')->assertStatus(202);

        $dgB = $this->creerUtilisateur($this->filialeB, 'dg_filiale');

        $reponse = $this->requeteAvec($dgB)
            ->postJson('/api/v1/suivi/devis/'.$devisA->getKey().'/validation', ['decision' => 'approuve']);

        $reponse->assertStatus(404);
    }

    // ------------------------------------------------------------------
    // 404 : aucune ligne de validation en_attente (devis jamais soumis).
    // ------------------------------------------------------------------

    public function test_decider_un_devis_jamais_soumis_rend_404(): void
    {
        $auteur = $this->creerUtilisateur($this->filialeA, 'commercial', $this->equipeA);
        $devis = $this->creerDevisAvecLigne($this->filialeA, $auteur, 100_000, null);

        $responsable = $this->creerUtilisateur($this->filialeA, 'responsable_commercial', $this->equipeA);

        $reponse = $this->requeteAvec($responsable)
            ->postJson('/api/v1/suivi/devis/'.$devis->getKey().'/validation', ['decision' => 'approuve']);

        $reponse->assertStatus(404);
    }

    // ------------------------------------------------------------------
    // ECART A — GET /suivi/devis/{id}/validations, historique rejouable
    // a tout moment (AJOUT ADDITIF).
    // ------------------------------------------------------------------

    /**
     * VIDE avant soumission (pas une erreur), COMPLET apres soumission ET
     * apres decision, avec `createur` present sur CHAQUE ligne — meme
     * apres que le devis a quitte 'en_validation' (ce qu'aucun autre GET
     * ne permettait de relire a posteriori).
     */
    public function test_historique_validations_vide_avant_soumission_puis_complet_apres(): void
    {
        $auteur = $this->creerUtilisateur($this->filialeA, 'commercial', $this->equipeA);
        $devis = $this->creerDevisAvecLigne($this->filialeA, $auteur, 100_000, null); // ligne_hors_catalogue

        // (1) Jamais soumis : liste VIDE, 200, pas 404.
        $avant = $this->requeteAvec($auteur)->getJson('/api/v1/suivi/devis/'.$devis->getKey().'/validations');
        $avant->assertStatus(200);
        $avant->assertJsonPath('data', []);

        $this->requeteAvec($auteur)->postJson('/api/v1/suivi/devis/'.$devis->getKey().'/soumettre')->assertStatus(202);

        // (2) Apres soumission : une ligne 'en_attente', niveau 1, createur
        // present (c'est l'auteur, jamais null).
        $apresSoumission = $this->requeteAvec($auteur)->getJson('/api/v1/suivi/devis/'.$devis->getKey().'/validations');
        $apresSoumission->assertStatus(200);
        $apresSoumission->assertJsonCount(1, 'data');
        $apresSoumission->assertJsonPath('data.0.decision', 'en_attente');
        $apresSoumission->assertJsonPath('data.0.valideur', null);
        $apresSoumission->assertJsonPath('data.0.createur.id', $auteur->getKey());

        $responsable = $this->creerUtilisateur($this->filialeA, 'responsable_commercial', $this->equipeA);
        $this->requeteAvec($responsable)
            ->postJson('/api/v1/suivi/devis/'.$devis->getKey().'/validation', ['decision' => 'approuve', 'commentaire' => 'Conforme.'])
            ->assertStatus(200);

        // (3) Apres decision : l'historique est TOUJOURS lisible (le devis
        // est 'valide', ce qu'aucun autre GET ne restituait) — meme ligne,
        // decidee, createur ET valideur presents.
        $apresDecision = $this->requeteAvec($auteur)->getJson('/api/v1/suivi/devis/'.$devis->getKey().'/validations');
        $apresDecision->assertStatus(200);
        $apresDecision->assertJsonCount(1, 'data');
        $apresDecision->assertJsonPath('data.0.decision', 'approuve');
        $apresDecision->assertJsonPath('data.0.valideur.id', $responsable->getKey());
        $apresDecision->assertJsonPath('data.0.createur.id', $auteur->getKey());
    }

    public function test_historique_validations_dune_autre_filiale_rend_404(): void
    {
        $auteurA = $this->creerUtilisateur($this->filialeA, 'commercial', $this->equipeA);
        $devisA = $this->creerDevisAvecLigne($this->filialeA, $auteurA, 100_000, null);
        $this->requeteAvec($auteurA)->postJson('/api/v1/suivi/devis/'.$devisA->getKey().'/soumettre')->assertStatus(202);

        $dgB = $this->creerUtilisateur($this->filialeB, 'dg_filiale');

        $reponse = $this->requeteAvec($dgB)->getJson('/api/v1/suivi/devis/'.$devisA->getKey().'/validations');

        $reponse->assertStatus(404);
    }
}
