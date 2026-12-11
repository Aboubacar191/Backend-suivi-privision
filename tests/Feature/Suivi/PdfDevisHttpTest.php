<?php

namespace Tests\Feature\Suivi;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Modules\Core\Models\Devis;
use Modules\Core\Models\Equipe;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Groupe;
use Modules\Core\Models\ModuleFiliale;
use Modules\Core\Models\Piste;
use Modules\Core\Models\Tiers;
use Modules\Core\Models\Utilisateur;
use Modules\Suivi\Models\LigneDevis;
use Tests\Support\CreeLesRoles;
use Tests\TestCase;

/**
 * Mission BACKEND-L4d-2 — couche HTTP de la generation du PDF : POST
 * /suivi/devis/{id}/pdf. API-L4 tag Document, ET-09, ET-12, RG-32,
 * ADR-L4-02, ADR-L4-06, ADR-L4-07.
 *
 * Le moteur lui-meme (rendu, gel du catalogue, budget) est PROUVE par
 * tests/Feature/Suivi/Services/GenerationPdfDevisTest.php : cette suite
 * prouve uniquement la couche HTTP — contrat, autorisation au niveau route,
 * codes HTTP, enveloppes de reponse, cloisonnement, et l'absence totale de
 * pdf_path dans toute sortie.
 */
class PdfDevisHttpTest extends TestCase
{
    use CreeLesRoles;
    use RefreshDatabase;

    private Groupe $groupe;

    private Filiale $filialeA;

    private Filiale $filialeB;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');

        $this->creeLesRoles();

        $this->groupe = Groupe::factory()->create();
        $this->filialeA = Filiale::factory()->for($this->groupe)->create();
        $this->filialeB = Filiale::factory()->for($this->groupe)->create();

        ModuleFiliale::query()->create(['filiale_id' => $this->filialeA->getKey(), 'module' => 'suivi', 'actif' => true]);
        ModuleFiliale::query()->create(['filiale_id' => $this->filialeB->getKey(), 'module' => 'suivi', 'actif' => true]);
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

    private function pisteAvecPorteur(Filiale $filiale, Utilisateur $porteur): Piste
    {
        $tiers = Tiers::factory()->create(['filiale_id' => $filiale->getKey()]);

        return Piste::factory()->create([
            'filiale_id' => $filiale->getKey(),
            'tiers_id' => $tiers->getKey(),
            'porteur_id' => $porteur->getKey(),
        ]);
    }

    /**
     * ADR-L4-05 (trigger trg_ligne_devis_immuable) — une ligne ne s'insere
     * QUE sur un devis 'brouillon' ou 'en_validation' : on cree donc le
     * devis brouillon, on lui ajoute sa ligne, PUIS on le fait basculer
     * 'valide' avec un numero.
     */
    private function devisNumerote(Filiale $filiale, Piste $piste, string $numero = 'ABJ-DEV-2026-0099'): Devis
    {
        $devis = Devis::factory()->for($piste)->create([
            'filiale_id' => $filiale->getKey(),
            'statut' => 'brouillon',
            'created_by' => $piste->porteur_id,
        ]);

        LigneDevis::factory()->for($devis, 'devis')->create(['filiale_id' => $filiale->getKey()]);

        $devis->numero = $numero;
        $devis->statut = 'valide';
        $devis->save();

        return $devis->refresh();
    }

    // --- Module inactif ---

    public function test_post_pdf_module_suivi_inactif_rend_404_jamais_403(): void
    {
        $filiale = Filiale::factory()->for($this->groupe)->create();
        $commercial = Utilisateur::factory()->create(['filiale_id' => $filiale->getKey()]);
        $commercial->assignRole('commercial');
        $piste = $this->pisteAvecPorteur($filiale, $commercial);
        $devis = $this->devisNumerote($filiale, $piste);

        $reponse = $this->requeteAvec($commercial)->postJson('/api/v1/suivi/devis/'.$devis->getKey().'/pdf');

        $reponse->assertStatus(404);
    }

    // --- Cas nominal et non-regeneration ---

    public function test_post_pdf_cas_nominal_genere_le_document(): void
    {
        $commercial = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $commercial->assignRole('commercial');
        $piste = $this->pisteAvecPorteur($this->filialeA, $commercial);
        $devis = $this->devisNumerote($this->filialeA, $piste);

        $reponse = $this->requeteAvec($commercial)->postJson('/api/v1/suivi/devis/'.$devis->getKey().'/pdf');

        $reponse->assertOk();
        $reponse->assertJsonPath('genere', true);
        $this->assertNotNull($reponse->json('pdf_url'));
        $this->assertNotNull($reponse->json('pdf_url_expire_at'));
        // ResultatPdfDevis : le pdf_url de premier niveau et devis.pdf_url
        // portent LA MEME VALEUR (API-L4, ResultatPdfDevis.devis).
        $this->assertSame($reponse->json('pdf_url'), $reponse->json('devis.pdf_url'));
        $this->assertSame($reponse->json('pdf_url_expire_at'), $reponse->json('devis.pdf_url_expire_at'));
    }

    /**
     * ADR-L4-06 regle 2 — LE SECOND APPEL EST NOMINAL, PAS UN ECHEC :
     * genere=false, meme document.
     */
    public function test_post_pdf_second_appel_ne_regenere_pas(): void
    {
        $commercial = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $commercial->assignRole('commercial');
        $piste = $this->pisteAvecPorteur($this->filialeA, $commercial);
        $devis = $this->devisNumerote($this->filialeA, $piste);

        $premiere = $this->requeteAvec($commercial)->postJson('/api/v1/suivi/devis/'.$devis->getKey().'/pdf');
        $premiere->assertOk();
        $premiere->assertJsonPath('genere', true);

        $seconde = $this->requeteAvec($commercial)->postJson('/api/v1/suivi/devis/'.$devis->getKey().'/pdf');
        $seconde->assertOk();
        $seconde->assertJsonPath('genere', false);
        $this->assertNotNull($seconde->json('pdf_url'));

        $this->assertCount(
            1,
            Storage::disk('local')->allFiles('devis/'.$this->filialeA->getKey().'/'.$devis->getKey())
        );
    }

    // --- Autorisation : commercial non auteur, dirigeant_groupe, admin_groupe ---

    public function test_post_pdf_refuse_pour_un_commercial_non_auteur(): void
    {
        $auteur = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $auteur->assignRole('commercial');
        $piste = $this->pisteAvecPorteur($this->filialeA, $auteur);
        $devis = $this->devisNumerote($this->filialeA, $piste);

        $autreCommercial = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $autreCommercial->assignRole('commercial');

        $reponse = $this->requeteAvec($autreCommercial)->postJson('/api/v1/suivi/devis/'.$devis->getKey().'/pdf');

        $reponse->assertStatus(403);
    }

    /**
     * RG-06, ADR-L4-08 — AUCUNE branche 'dirigeant_groupe' sur cette
     * ecriture : generer produit un fichier et renseigne une colonne.
     */
    public function test_post_pdf_refuse_pour_un_dirigeant_groupe(): void
    {
        $auteur = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $auteur->assignRole('commercial');
        $piste = $this->pisteAvecPorteur($this->filialeA, $auteur);
        $devis = $this->devisNumerote($this->filialeA, $piste);

        $dirigeant = Utilisateur::factory()->compteGroupe()->create();
        $dirigeant->assignRole('dirigeant_groupe');

        $reponse = $this->requeteAvec($dirigeant, $this->filialeA->getKey())
            ->postJson('/api/v1/suivi/devis/'.$devis->getKey().'/pdf');

        $reponse->assertStatus(403);
    }

    /**
     * ARCHI-L4 modele_donnees : suivi_article, suivi_ligne_devis et
     * suivi_validation_devis sont de nature COMMERCIALE — leur Global Scope
     * lit perimetreCommercial(), qui rend un ensemble VIDE pour
     * admin_groupe (Utilisateur::perimetreCommercial(), « admin_groupe :
     * ABSENCE D'OCTROI volontaire »). Le devis n'est donc meme pas trouve
     * (findOrFail echoue AVANT que ValidationDevisPolicy/LigneDevisPolicy
     * ne soit consultee) : 404, PAS 403 — MEME comportement que
     * tests/Feature/Suivi/LignesDevisHttpTest.php::
     * test_get_lignes_admin_groupe_seul_rend_404. La branche
     * 'admin_groupe' => false de LigneDevisPolicy::update existe pour le
     * cas ou le Global Scope serait un jour leve (defense en profondeur),
     * mais elle n'est pas ce qui produit CE statut HTTP precis.
     */
    public function test_post_pdf_refuse_pour_un_admin_groupe(): void
    {
        $auteur = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $auteur->assignRole('commercial');
        $piste = $this->pisteAvecPorteur($this->filialeA, $auteur);
        $devis = $this->devisNumerote($this->filialeA, $piste);

        $admin = Utilisateur::factory()->compteGroupe()->create();
        $admin->assignRole('admin_groupe');

        $reponse = $this->requeteAvec($admin, $this->filialeA->getKey())
            ->postJson('/api/v1/suivi/devis/'.$devis->getKey().'/pdf');

        $reponse->assertStatus(404);
    }

    // --- Autorisation positive : responsable_commercial et dg_filiale ---

    public function test_post_pdf_autorise_pour_le_responsable_commercial_de_lequipe(): void
    {
        $equipe = Equipe::factory()->for($this->filialeA, 'filiale')->create();
        $commercial = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey(), 'equipe_id' => $equipe->getKey()]);
        $commercial->assignRole('commercial');

        // Database\Factories\Core\PisteFactory::afterCreating() cree DEJA
        // l'affectation 'porteur' active pour $commercial (voir
        // definirPorteur()) : aucune AffectationPiste supplementaire n'est
        // necessaire, et en creer une ici violerait l'index unique
        // uq_affectation_piste_active (piste_id, utilisateur_id).
        $piste = $this->pisteAvecPorteur($this->filialeA, $commercial);

        $devis = $this->devisNumerote($this->filialeA, $piste);

        $responsable = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey(), 'equipe_id' => $equipe->getKey()]);
        $responsable->assignRole('responsable_commercial');

        $reponse = $this->requeteAvec($responsable)->postJson('/api/v1/suivi/devis/'.$devis->getKey().'/pdf');

        $reponse->assertOk();
        $reponse->assertJsonPath('genere', true);
    }

    public function test_post_pdf_autorise_pour_le_dg_de_la_filiale(): void
    {
        $commercial = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $commercial->assignRole('commercial');
        $piste = $this->pisteAvecPorteur($this->filialeA, $commercial);
        $devis = $this->devisNumerote($this->filialeA, $piste);

        $dg = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $dg->assignRole('dg_filiale');

        $reponse = $this->requeteAvec($dg)->postJson('/api/v1/suivi/devis/'.$devis->getKey().'/pdf');

        $reponse->assertOk();
        $reponse->assertJsonPath('genere', true);
    }

    // --- Cloisonnement par filiale ---

    public function test_post_pdf_cloisonnement_par_filiale_rend_404(): void
    {
        $auteurA = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $auteurA->assignRole('commercial');
        $pisteA = $this->pisteAvecPorteur($this->filialeA, $auteurA);
        $devisA = $this->devisNumerote($this->filialeA, $pisteA);

        $dgB = Utilisateur::factory()->create(['filiale_id' => $this->filialeB->getKey()]);
        $dgB->assignRole('dg_filiale');

        $reponse = $this->requeteAvec($dgB)->postJson('/api/v1/suivi/devis/'.$devisA->getKey().'/pdf');

        $reponse->assertStatus(404);
    }

    // --- RG-32 : seul un devis numerote peut etre edite ---

    public function test_post_pdf_refuse_un_devis_brouillon(): void
    {
        $commercial = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $commercial->assignRole('commercial');
        $piste = $this->pisteAvecPorteur($this->filialeA, $commercial);
        $devis = Devis::factory()->for($piste)->create([
            'filiale_id' => $this->filialeA->getKey(),
            'statut' => 'brouillon',
            'created_by' => $commercial->getKey(),
        ]);
        LigneDevis::factory()->for($devis, 'devis')->create(['filiale_id' => $this->filialeA->getKey()]);

        $reponse = $this->requeteAvec($commercial)->postJson('/api/v1/suivi/devis/'.$devis->getKey().'/pdf');

        $reponse->assertStatus(409);
        $reponse->assertJsonPath('code', 'devis_non_numerote');
    }

    public function test_post_pdf_refuse_un_devis_en_validation(): void
    {
        $commercial = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $commercial->assignRole('commercial');
        $piste = $this->pisteAvecPorteur($this->filialeA, $commercial);
        $devis = Devis::factory()->for($piste)->create([
            'filiale_id' => $this->filialeA->getKey(),
            'statut' => 'en_validation',
            'created_by' => $commercial->getKey(),
        ]);
        LigneDevis::factory()->for($devis, 'devis')->create(['filiale_id' => $this->filialeA->getKey()]);

        $reponse = $this->requeteAvec($commercial)->postJson('/api/v1/suivi/devis/'.$devis->getKey().'/pdf');

        $reponse->assertStatus(409);
        $reponse->assertJsonPath('code', 'devis_non_numerote');
    }

    // --- Corps de requete ---

    public function test_post_pdf_corps_non_vide_rend_422_sans_code(): void
    {
        $commercial = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $commercial->assignRole('commercial');
        $piste = $this->pisteAvecPorteur($this->filialeA, $commercial);
        $devis = $this->devisNumerote($this->filialeA, $piste);

        $reponse = $this->requeteAvec($commercial)
            ->postJson('/api/v1/suivi/devis/'.$devis->getKey().'/pdf', ['nom_fichier' => 'x.pdf']);

        $reponse->assertStatus(422);
        $reponse->assertJsonMissingPath('code');
    }

    // --- ET-09/ADR-L4-07 : pdf_path ne sort JAMAIS ---

    public function test_pdf_path_najamais_expose_dans_la_reponse_de_generation(): void
    {
        $commercial = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $commercial->assignRole('commercial');
        $piste = $this->pisteAvecPorteur($this->filialeA, $commercial);
        $devis = $this->devisNumerote($this->filialeA, $piste);

        $reponse = $this->requeteAvec($commercial)->postJson('/api/v1/suivi/devis/'.$devis->getKey().'/pdf');

        $reponse->assertOk();
        $corpsBrut = $reponse->getContent();
        $this->assertStringNotContainsString('pdf_path', $corpsBrut);

        $devis->refresh();
        $this->assertNotNull($devis->pdf_path);
        $this->assertStringNotContainsString($devis->pdf_path, $corpsBrut);
    }

    public function test_pdf_path_najamais_expose_dans_un_corps_derreur(): void
    {
        $commercial = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $commercial->assignRole('commercial');
        $piste = $this->pisteAvecPorteur($this->filialeA, $commercial);
        $devis = Devis::factory()->for($piste)->create([
            'filiale_id' => $this->filialeA->getKey(),
            'statut' => 'brouillon',
            'created_by' => $commercial->getKey(),
        ]);
        LigneDevis::factory()->for($devis, 'devis')->create(['filiale_id' => $this->filialeA->getKey()]);

        $reponse = $this->requeteAvec($commercial)->postJson('/api/v1/suivi/devis/'.$devis->getKey().'/pdf');

        $reponse->assertStatus(409);
        $this->assertStringNotContainsString('pdf_path', $reponse->getContent());
    }
}
