<?php

namespace Tests\Feature\Suivi;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Groupe;
use Modules\Core\Models\Utilisateur;
use Modules\Suivi\Models\ModeleDevis;
use Tests\Support\CreeLesRoles;
use Tests\TestCase;

/**
 * Mission dev-backend (ecran 95 « Modele de devis ») — GET+PATCH
 * /filiales/{id}/modele-devis, POST /filiales/{id}/modele-devis/logo, et le
 * point de livraison signe GET /filiales/{id}/modele-devis/logo.
 */
class ModeleDevisHttpTest extends TestCase
{
    use CreeLesRoles;
    use RefreshDatabase;

    private Filiale $filialeA;

    private Filiale $filialeB;

    private Utilisateur $dgFiliale;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');

        $this->creeLesRoles();

        $groupe = Groupe::factory()->create();
        $this->filialeA = Filiale::factory()->for($groupe)->create();
        $this->filialeB = Filiale::factory()->for($groupe)->create();

        $this->dgFiliale = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $this->dgFiliale->assignRole('dg_filiale');
    }

    private function requeteAvec(Utilisateur $utilisateur): static
    {
        Auth::forgetGuards();

        return $this->withHeader('Authorization', 'Bearer '.$utilisateur->createToken('api')->plainTextToken);
    }

    /**
     * Fichier avec un CONTENU REEL (pas UploadedFile::fake()) : la regle
     * Laravel 'mimetypes' lit le contenu via finfo, comme en production.
     * Octets d'un PNG 1x1 VALIDE connu (pas seulement sa signature d'en-tete) :
     * GD n'etant pas garanti present sur l'environnement d'execution, ce
     * fichier est ecrit tel quel plutot que genere par imagepng().
     */
    private function imagePngReelle(string $nomClient = 'logo.png'): UploadedFile
    {
        $cheminMinimal = tempnam(sys_get_temp_dir(), 'logo_test_').'.png';
        $octetsPng = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII=');
        file_put_contents($cheminMinimal, $octetsPng);

        return new UploadedFile($cheminMinimal, $nomClient, null, null, true);
    }

    public function test_lecture_rend_des_champs_null_et_aucune_ligne_creee_quand_rien_nest_regle(): void
    {
        $reponse = $this->requeteAvec($this->dgFiliale)
            ->getJson('/api/v1/filiales/'.$this->filialeA->getKey().'/modele-devis');

        $reponse->assertOk();
        $reponse->assertJsonPath('data.filiale_id', $this->filialeA->getKey());
        $reponse->assertJsonPath('data.entete', null);
        $reponse->assertJsonPath('data.pied', null);
        $reponse->assertJsonPath('data.mentions_legales', null);
        $reponse->assertJsonPath('data.logo_url', null);
        $reponse->assertJsonPath('data.logo_url_expire_at', null);

        $this->assertDatabaseCount('suivi_modele_devis', 0);
    }

    public function test_ecriture_upsert_cree_la_ligne_puis_la_met_a_jour(): void
    {
        $reponse1 = $this->requeteAvec($this->dgFiliale)
            ->patchJson('/api/v1/filiales/'.$this->filialeA->getKey().'/modele-devis', [
                'entete' => 'En-tete v1',
            ]);

        $reponse1->assertOk();
        $reponse1->assertJsonPath('data.entete', 'En-tete v1');
        $this->assertDatabaseCount('suivi_modele_devis', 1);

        $reponse2 = $this->requeteAvec($this->dgFiliale)
            ->patchJson('/api/v1/filiales/'.$this->filialeA->getKey().'/modele-devis', [
                'pied' => 'Pied v1',
            ]);

        $reponse2->assertOk();
        // CHAMP NON RESOUMIS CONSERVE SA VALEUR PRECEDENTE (upsert partiel).
        $reponse2->assertJsonPath('data.entete', 'En-tete v1');
        $reponse2->assertJsonPath('data.pied', 'Pied v1');
        $this->assertDatabaseCount('suivi_modele_devis', 1);
    }

    public function test_ecriture_refusee_a_un_commercial(): void
    {
        $commercial = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $commercial->assignRole('commercial');

        $reponse = $this->requeteAvec($commercial)
            ->patchJson('/api/v1/filiales/'.$this->filialeA->getKey().'/modele-devis', [
                'entete' => 'Tentative',
            ]);

        $reponse->assertStatus(403);
    }

    /**
     * MEME PATRON QUE Modules\Core\Http\Controllers\ParametreFilialeController
     * (FilialePolicy::view, explicitement appelee sur la Filiale du chemin,
     * Filiale N'ETANT PAS elle-meme sous Global Scope) : un refus de
     * perimetre ici est un 403 (RG-06), jamais un 404 — a la difference des
     * endpoints qui s'appuient sur le Global Scope d'un MODELE SCOPE par
     * filiale_id (ex. Devis::findOrFail(), ou le Global Scope rend la ligne
     * introuvable avant meme que la Policy ne soit consultee).
     */
    public function test_lecture_dune_autre_filiale_est_refusee(): void
    {
        $reponse = $this->requeteAvec($this->dgFiliale)
            ->getJson('/api/v1/filiales/'.$this->filialeB->getKey().'/modele-devis');

        $reponse->assertStatus(403);
    }

    public function test_televersement_du_logo_est_valide_et_rend_une_url_signee(): void
    {
        $reponse = $this->requeteAvec($this->dgFiliale)
            ->post('/api/v1/filiales/'.$this->filialeA->getKey().'/modele-devis/logo', [
                'logo' => $this->imagePngReelle(),
            ]);

        $reponse->assertOk();
        $url = $reponse->json('data.logo_url');
        $this->assertNotNull($url);
        $this->assertNotNull($reponse->json('data.logo_url_expire_at'));

        $modele = ModeleDevis::withoutGlobalScopes()->where('filiale_id', $this->filialeA->getKey())->first();
        $this->assertNotNull($modele);
        $this->assertNotNull($modele->logo_path);
        Storage::disk('local')->assertExists($modele->logo_path);
        $this->assertStringStartsWith('logo-filiale/'.$this->filialeA->getKey().'/', $modele->logo_path);
    }

    public function test_televersement_dun_pdf_est_refuse_type_mime_reel(): void
    {
        $chemin = tempnam(sys_get_temp_dir(), 'logo_pdf_test_');
        file_put_contents($chemin, "%PDF-1.4\n1 0 obj<< >>\nendobj\ntrailer<< >>\n%%EOF");
        $fauxLogo = new UploadedFile($chemin, 'logo.png', null, null, true);

        $reponse = $this->requeteAvec($this->dgFiliale)
            ->post('/api/v1/filiales/'.$this->filialeA->getKey().'/modele-devis/logo', [
                'logo' => $fauxLogo,
            ]);

        $reponse->assertStatus(422);
        $this->assertArrayHasKey('logo', $reponse->json('errors'));

        $this->assertDatabaseCount('suivi_modele_devis', 0);
    }

    public function test_remplacement_du_logo_supprime_lancien_fichier(): void
    {
        $premiere = $this->requeteAvec($this->dgFiliale)
            ->post('/api/v1/filiales/'.$this->filialeA->getKey().'/modele-devis/logo', [
                'logo' => $this->imagePngReelle(),
            ]);
        $premiere->assertOk();

        $ancienChemin = ModeleDevis::withoutGlobalScopes()
            ->where('filiale_id', $this->filialeA->getKey())
            ->first()
            ->logo_path;

        $seconde = $this->requeteAvec($this->dgFiliale)
            ->post('/api/v1/filiales/'.$this->filialeA->getKey().'/modele-devis/logo', [
                'logo' => $this->imagePngReelle('logo2.png'),
            ]);
        $seconde->assertOk();

        $nouveauChemin = ModeleDevis::withoutGlobalScopes()
            ->where('filiale_id', $this->filialeA->getKey())
            ->first()
            ->logo_path;

        $this->assertNotSame($ancienChemin, $nouveauChemin);
        Storage::disk('local')->assertMissing($ancienChemin);
        Storage::disk('local')->assertExists($nouveauChemin);
    }

    public function test_url_signee_permet_de_telecharger_le_logo(): void
    {
        $televersement = $this->requeteAvec($this->dgFiliale)
            ->post('/api/v1/filiales/'.$this->filialeA->getKey().'/modele-devis/logo', [
                'logo' => $this->imagePngReelle(),
            ]);

        $url = $televersement->json('data.logo_url');

        $telechargement = $this->requeteAvec($this->dgFiliale)->get($url);

        $telechargement->assertOk();
    }

    public function test_url_signee_expiree_est_refusee(): void
    {
        $televersement = $this->requeteAvec($this->dgFiliale)
            ->post('/api/v1/filiales/'.$this->filialeA->getKey().'/modele-devis/logo', [
                'logo' => $this->imagePngReelle(),
            ]);
        $televersement->assertOk();

        $urlExpiree = URL::temporarySignedRoute(
            'modele-devis.logo',
            Carbon::now()->subMinute(),
            ['filiale' => $this->filialeA->getKey()],
        );

        $this->requeteAvec($this->dgFiliale)
            ->get($urlExpiree)
            ->assertStatus(403);
    }

    /**
     * MEME RAISON QUE test_lecture_dune_autre_filiale_est_refusee() :
     * livrerLogo() appelle explicitement FilialePolicy::view sur la
     * Filiale du chemin (toujours trouvee, Filiale n'etant pas elle-meme
     * sous Global Scope) — un refus de perimetre y est donc un 403,
     * jamais un 404, a la difference de devis.bon-accord/devis.pdf (qui
     * s'appuient sur le Global Scope d'un Devis, introuvable pour un
     * appelant hors perimetre).
     */
    public function test_telechargement_du_logo_dune_autre_filiale_est_refuse(): void
    {
        $televersement = $this->requeteAvec($this->dgFiliale)
            ->post('/api/v1/filiales/'.$this->filialeA->getKey().'/modele-devis/logo', [
                'logo' => $this->imagePngReelle(),
            ]);
        $televersement->assertOk();

        $autreGroupe = Groupe::factory()->create();
        $autreFiliale = Filiale::factory()->for($autreGroupe)->create();
        $autreAdmin = Utilisateur::factory()->create(['filiale_id' => $autreFiliale->getKey()]);
        $autreAdmin->assignRole('dg_filiale');

        $url = URL::temporarySignedRoute(
            'modele-devis.logo',
            now()->addMinutes(15),
            ['filiale' => $this->filialeA->getKey()],
        );

        $this->requeteAvec($autreAdmin)
            ->get($url)
            ->assertStatus(403);
    }

    // =====================================================================
    // SPEC-DEVIS-2026-0001 (2026-10-09) — sept nouveaux reglages de
    // personnalisation fine du PDF, et le cachet numerise.
    // =====================================================================

    public function test_lecture_rend_les_defauts_des_sept_nouveaux_reglages_quand_rien_nest_regle(): void
    {
        $reponse = $this->requeteAvec($this->dgFiliale)
            ->getJson('/api/v1/filiales/'.$this->filialeA->getKey().'/modele-devis');

        $reponse->assertOk();
        $reponse->assertJsonPath('data.couleur_principale', null);
        $reponse->assertJsonPath('data.cachet_url', null);
        $reponse->assertJsonPath('data.cachet_url_expire_at', null);
        $reponse->assertJsonPath('data.intitule_document', null);
        $reponse->assertJsonPath('data.cles_conditions_commerciales', null);
        $reponse->assertJsonPath('data.libelles_colonnes', null);
        // VALEUR STOCKEE BRUTE : les trois booleens valent true tant
        // qu'aucune ligne n'existe (defaut de colonne), PAS null.
        $reponse->assertJsonPath('data.afficher_sous_totaux_sections', true);
        $reponse->assertJsonPath('data.afficher_montant_lettres', true);
        $reponse->assertJsonPath('data.afficher_signature_commercial', true);
    }

    public function test_ecriture_couleur_principale_valide_et_rejette_un_format_errone(): void
    {
        $valide = $this->requeteAvec($this->dgFiliale)
            ->patchJson('/api/v1/filiales/'.$this->filialeA->getKey().'/modele-devis', [
                'couleur_principale' => '#1A2B3C',
            ]);
        $valide->assertOk();
        $valide->assertJsonPath('data.couleur_principale', '#1A2B3C');

        $invalide = $this->requeteAvec($this->dgFiliale)
            ->patchJson('/api/v1/filiales/'.$this->filialeA->getKey().'/modele-devis', [
                'couleur_principale' => 'bleu',
            ]);
        $invalide->assertStatus(422);
        $this->assertArrayHasKey('couleur_principale', $invalide->json('errors'));
    }

    public function test_ecriture_intitule_document(): void
    {
        $reponse = $this->requeteAvec($this->dgFiliale)
            ->patchJson('/api/v1/filiales/'.$this->filialeA->getKey().'/modele-devis', [
                'intitule_document' => 'Proposition commerciale',
            ]);

        $reponse->assertOk();
        $reponse->assertJsonPath('data.intitule_document', 'Proposition commerciale');
    }

    public function test_ecriture_cles_conditions_commerciales_valide_lordre_et_rejette_une_cle_mal_formee(): void
    {
        $valide = $this->requeteAvec($this->dgFiliale)
            ->patchJson('/api/v1/filiales/'.$this->filialeA->getKey().'/modele-devis', [
                'cles_conditions_commerciales' => ['garantie', 'conditions_paiement'],
            ]);
        $valide->assertOk();
        $valide->assertJsonPath('data.cles_conditions_commerciales', ['garantie', 'conditions_paiement']);

        $invalide = $this->requeteAvec($this->dgFiliale)
            ->patchJson('/api/v1/filiales/'.$this->filialeA->getKey().'/modele-devis', [
                'cles_conditions_commerciales' => ['Cle-Invalide!'],
            ]);
        $invalide->assertStatus(422);
        $this->assertArrayHasKey('cles_conditions_commerciales.0', $invalide->json('errors'));
    }

    public function test_ecriture_libelles_colonnes_valide_les_cles_fermees_et_rejette_une_cle_inconnue(): void
    {
        $valide = $this->requeteAvec($this->dgFiliale)
            ->patchJson('/api/v1/filiales/'.$this->filialeA->getKey().'/modele-devis', [
                'libelles_colonnes' => ['designation' => 'Produit / Description', 'tva' => 'Taxe'],
            ]);
        $valide->assertOk();
        $valide->assertJsonPath('data.libelles_colonnes.designation', 'Produit / Description');
        $valide->assertJsonPath('data.libelles_colonnes.tva', 'Taxe');

        $invalide = $this->requeteAvec($this->dgFiliale)
            ->patchJson('/api/v1/filiales/'.$this->filialeA->getKey().'/modele-devis', [
                'libelles_colonnes' => ['designation' => 'OK', 'cle_inconnue' => 'Intruse'],
            ]);
        $invalide->assertStatus(422);
        $this->assertArrayHasKey('libelles_colonnes', $invalide->json('errors'));
    }

    public function test_ecriture_des_trois_booleens_refuse_null_mais_accepte_false(): void
    {
        $refuse = $this->requeteAvec($this->dgFiliale)
            ->patchJson('/api/v1/filiales/'.$this->filialeA->getKey().'/modele-devis', [
                'afficher_montant_lettres' => null,
            ]);
        $refuse->assertStatus(422);
        $this->assertArrayHasKey('afficher_montant_lettres', $refuse->json('errors'));

        $accepte = $this->requeteAvec($this->dgFiliale)
            ->patchJson('/api/v1/filiales/'.$this->filialeA->getKey().'/modele-devis', [
                'afficher_sous_totaux_sections' => false,
                'afficher_montant_lettres' => false,
                'afficher_signature_commercial' => false,
            ]);
        $accepte->assertOk();
        $accepte->assertJsonPath('data.afficher_sous_totaux_sections', false);
        $accepte->assertJsonPath('data.afficher_montant_lettres', false);
        $accepte->assertJsonPath('data.afficher_signature_commercial', false);
    }

    public function test_cachet_path_est_prohibited_sur_le_patch(): void
    {
        $reponse = $this->requeteAvec($this->dgFiliale)
            ->patchJson('/api/v1/filiales/'.$this->filialeA->getKey().'/modele-devis', [
                'cachet_path' => 'cachet-filiale/1/intrus.png',
            ]);

        $reponse->assertStatus(422);
        $this->assertArrayHasKey('cachet_path', $reponse->json('errors'));
    }

    public function test_televersement_du_cachet_est_valide_et_rend_une_url_signee(): void
    {
        $reponse = $this->requeteAvec($this->dgFiliale)
            ->post('/api/v1/filiales/'.$this->filialeA->getKey().'/modele-devis/cachet', [
                'cachet' => $this->imagePngReelle('cachet.png'),
            ]);

        $reponse->assertOk();
        $url = $reponse->json('data.cachet_url');
        $this->assertNotNull($url);
        $this->assertNotNull($reponse->json('data.cachet_url_expire_at'));

        $modele = ModeleDevis::withoutGlobalScopes()->where('filiale_id', $this->filialeA->getKey())->first();
        $this->assertNotNull($modele);
        $this->assertNotNull($modele->cachet_path);
        Storage::disk('local')->assertExists($modele->cachet_path);
        $this->assertStringStartsWith('cachet-filiale/'.$this->filialeA->getKey().'/', $modele->cachet_path);
    }

    public function test_televersement_dun_pdf_comme_cachet_est_refuse_type_mime_reel(): void
    {
        $chemin = tempnam(sys_get_temp_dir(), 'cachet_pdf_test_');
        file_put_contents($chemin, "%PDF-1.4\n1 0 obj<< >>\nendobj\ntrailer<< >>\n%%EOF");
        $fauxCachet = new UploadedFile($chemin, 'cachet.png', null, null, true);

        $reponse = $this->requeteAvec($this->dgFiliale)
            ->post('/api/v1/filiales/'.$this->filialeA->getKey().'/modele-devis/cachet', [
                'cachet' => $fauxCachet,
            ]);

        $reponse->assertStatus(422);
        $this->assertArrayHasKey('cachet', $reponse->json('errors'));

        $this->assertDatabaseCount('suivi_modele_devis', 0);
    }

    public function test_remplacement_du_cachet_supprime_lancien_fichier(): void
    {
        $premiere = $this->requeteAvec($this->dgFiliale)
            ->post('/api/v1/filiales/'.$this->filialeA->getKey().'/modele-devis/cachet', [
                'cachet' => $this->imagePngReelle('cachet.png'),
            ]);
        $premiere->assertOk();

        $ancienChemin = ModeleDevis::withoutGlobalScopes()
            ->where('filiale_id', $this->filialeA->getKey())
            ->first()
            ->cachet_path;

        $seconde = $this->requeteAvec($this->dgFiliale)
            ->post('/api/v1/filiales/'.$this->filialeA->getKey().'/modele-devis/cachet', [
                'cachet' => $this->imagePngReelle('cachet2.png'),
            ]);
        $seconde->assertOk();

        $nouveauChemin = ModeleDevis::withoutGlobalScopes()
            ->where('filiale_id', $this->filialeA->getKey())
            ->first()
            ->cachet_path;

        $this->assertNotSame($ancienChemin, $nouveauChemin);
        Storage::disk('local')->assertMissing($ancienChemin);
        Storage::disk('local')->assertExists($nouveauChemin);
    }

    public function test_url_signee_permet_de_telecharger_le_cachet(): void
    {
        $televersement = $this->requeteAvec($this->dgFiliale)
            ->post('/api/v1/filiales/'.$this->filialeA->getKey().'/modele-devis/cachet', [
                'cachet' => $this->imagePngReelle('cachet.png'),
            ]);

        $url = $televersement->json('data.cachet_url');

        $telechargement = $this->requeteAvec($this->dgFiliale)->get($url);

        $telechargement->assertOk();
    }

    public function test_telechargement_du_cachet_dune_autre_filiale_est_refuse(): void
    {
        $televersement = $this->requeteAvec($this->dgFiliale)
            ->post('/api/v1/filiales/'.$this->filialeA->getKey().'/modele-devis/cachet', [
                'cachet' => $this->imagePngReelle('cachet.png'),
            ]);
        $televersement->assertOk();

        $autreGroupe = Groupe::factory()->create();
        $autreFiliale = Filiale::factory()->for($autreGroupe)->create();
        $autreAdmin = Utilisateur::factory()->create(['filiale_id' => $autreFiliale->getKey()]);
        $autreAdmin->assignRole('dg_filiale');

        $url = URL::temporarySignedRoute(
            'modele-devis.cachet',
            now()->addMinutes(15),
            ['filiale' => $this->filialeA->getKey()],
        );

        $this->requeteAvec($autreAdmin)
            ->get($url)
            ->assertStatus(403);
    }
}
