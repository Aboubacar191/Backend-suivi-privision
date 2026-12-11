<?php

namespace Tests\Feature\Core;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Groupe;
use Modules\Core\Models\PerimetreSupervision;
use Modules\Core\Models\Utilisateur;
use Tests\Support\CreeLesRoles;
use Tests\TestCase;

/**
 * Decision utilisateur directe du 22/10/2026 (docs/decisions.md) —
 * core_filiale.logo_path existait deja en base (migration
 * 2026_09_15_000011_create_core_filiale_table) mais n'avait jamais ete relie
 * a une route : colonne dormante, meme situation que utilisateur.deux_facteurs
 * avant la 2FA. POST /filiales/{id}/logo (televersement, FilialePolicy::update,
 * admin_groupe seul) et GET /filiales/{id}/logo (livraison signee, route
 * nommee 'filiales.logo', FilialePolicy::view, cinq roles avec perimetre).
 *
 * MEME PATRON DE TEST QUE tests/Feature/Suivi/ModeleDevisHttpTest.php (lu
 * avant d'ecrire ce fichier), adapte : ici logo_path vit DIRECTEMENT sur
 * Filiale (pas d'upsert implicite sur une table separee).
 */
class FilialeLogoHttpTest extends TestCase
{
    use CreeLesRoles;
    use RefreshDatabase;

    private Filiale $filialeA;

    private Filiale $filialeB;

    private Utilisateur $admin;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');

        $this->creeLesRoles();

        $groupe = Groupe::factory()->create();
        $this->filialeA = Filiale::factory()->for($groupe)->create();
        $this->filialeB = Filiale::factory()->for($groupe)->create();

        $this->admin = Utilisateur::factory()->compteGroupe()->create();
        $this->admin->assignRole('admin_groupe');
    }

    private function requeteAvec(Utilisateur $utilisateur): static
    {
        Auth::forgetGuards();

        return $this->withHeader('Authorization', 'Bearer '.$utilisateur->createToken('api')->plainTextToken);
    }

    /**
     * Fichier avec un CONTENU REEL (pas UploadedFile::fake()) : la regle
     * Laravel 'mimetypes' lit le contenu via finfo, comme en production.
     * Octets d'un PNG 1x1 VALIDE connu.
     */
    private function imagePngReelle(string $nomClient = 'logo.png'): UploadedFile
    {
        $cheminMinimal = tempnam(sys_get_temp_dir(), 'logo_filiale_test_').'.png';
        $octetsPng = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII=');
        file_put_contents($cheminMinimal, $octetsPng);

        return new UploadedFile($cheminMinimal, $nomClient, null, null, true);
    }

    public function test_televersement_du_logo_par_admin_groupe_est_valide_et_rend_une_url_signee(): void
    {
        $reponse = $this->requeteAvec($this->admin)
            ->post('/api/v1/filiales/'.$this->filialeA->getKey().'/logo', [
                'logo' => $this->imagePngReelle(),
            ]);

        $reponse->assertOk();
        $url = $reponse->json('logo_url');
        $this->assertNotNull($url);
        $this->assertNotNull($reponse->json('logo_url_expire_at'));
        $this->assertArrayNotHasKey('logo_path', $reponse->json());

        $filiale = Filiale::query()->find($this->filialeA->getKey());
        $this->assertNotNull($filiale->logo_path);
        Storage::disk('local')->assertExists($filiale->logo_path);
        $this->assertStringStartsWith('logo-filiale/'.$this->filialeA->getKey().'/', $filiale->logo_path);
    }

    /**
     * ADDENDUM (audit page Parametres dg_filiale, 05/12/2026, decision
     * utilisateur explicite) — dg_filiale EXCLU de cette liste : extrait
     * ci-dessous (test_televersement_par_dg_filiale_sur_sa_propre_filiale_*),
     * il a desormais le meme droit que gererParametres() sur sa PROPRE
     * filiale (FilialePolicy::update()).
     */
    public function test_televersement_refuse_a_tout_role_autre_que_admin_groupe(): void
    {
        foreach (['commercial', 'responsable_commercial', 'dirigeant_groupe'] as $role) {
            $utilisateur = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
            $utilisateur->assignRole($role);

            if ($role === 'dirigeant_groupe') {
                PerimetreSupervision::query()->create([
                    'utilisateur_id' => $utilisateur->getKey(),
                    'filiale_id' => $this->filialeA->getKey(),
                    'attribue_par' => $this->admin->getKey(),
                    'attribue_at' => now(),
                ]);
            }

            $reponse = $this->requeteAvec($utilisateur)
                ->post('/api/v1/filiales/'.$this->filialeA->getKey().'/logo', [
                    'logo' => $this->imagePngReelle(),
                ]);

            $reponse->assertStatus(403);
        }
    }

    public function test_televersement_par_dg_filiale_sur_sa_propre_filiale_est_valide(): void
    {
        $dgFiliale = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $dgFiliale->assignRole('dg_filiale');

        $reponse = $this->requeteAvec($dgFiliale)
            ->post('/api/v1/filiales/'.$this->filialeA->getKey().'/logo', [
                'logo' => $this->imagePngReelle(),
            ]);

        $reponse->assertOk();
        $this->assertNotNull(Filiale::query()->find($this->filialeA->getKey())->logo_path);
    }

    public function test_televersement_par_dg_filiale_sur_une_autre_filiale_est_refuse_403(): void
    {
        $dgFiliale = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $dgFiliale->assignRole('dg_filiale');

        $reponse = $this->requeteAvec($dgFiliale)
            ->post('/api/v1/filiales/'.$this->filialeB->getKey().'/logo', [
                'logo' => $this->imagePngReelle(),
            ]);

        $reponse->assertStatus(403);
    }

    public function test_televersement_dun_pdf_est_refuse_type_mime_reel(): void
    {
        $chemin = tempnam(sys_get_temp_dir(), 'logo_pdf_test_');
        file_put_contents($chemin, "%PDF-1.4\n1 0 obj<< >>\nendobj\ntrailer<< >>\n%%EOF");
        $fauxLogo = new UploadedFile($chemin, 'logo.png', null, null, true);

        $reponse = $this->requeteAvec($this->admin)
            ->post('/api/v1/filiales/'.$this->filialeA->getKey().'/logo', [
                'logo' => $fauxLogo,
            ]);

        $reponse->assertStatus(422);
        $this->assertArrayHasKey('logo', $reponse->json('errors'));

        $filiale = Filiale::query()->find($this->filialeA->getKey());
        $this->assertNull($filiale->logo_path);
    }

    public function test_remplacement_du_logo_supprime_lancien_fichier_apres_ecriture_du_nouveau(): void
    {
        $premiere = $this->requeteAvec($this->admin)
            ->post('/api/v1/filiales/'.$this->filialeA->getKey().'/logo', [
                'logo' => $this->imagePngReelle(),
            ]);
        $premiere->assertOk();

        $ancienChemin = Filiale::query()->find($this->filialeA->getKey())->logo_path;

        $seconde = $this->requeteAvec($this->admin)
            ->post('/api/v1/filiales/'.$this->filialeA->getKey().'/logo', [
                'logo' => $this->imagePngReelle('logo2.png'),
            ]);
        $seconde->assertOk();

        $nouveauChemin = Filiale::query()->find($this->filialeA->getKey())->logo_path;

        $this->assertNotSame($ancienChemin, $nouveauChemin);
        Storage::disk('local')->assertMissing($ancienChemin);
        Storage::disk('local')->assertExists($nouveauChemin);
    }

    public function test_url_signee_permet_de_telecharger_le_logo_pour_les_cinq_roles_dans_leur_perimetre(): void
    {
        $televersement = $this->requeteAvec($this->admin)
            ->post('/api/v1/filiales/'.$this->filialeA->getKey().'/logo', [
                'logo' => $this->imagePngReelle(),
            ]);
        $televersement->assertOk();

        $dirigeant = Utilisateur::factory()->compteGroupe()->create();
        $dirigeant->assignRole('dirigeant_groupe');
        PerimetreSupervision::query()->create([
            'utilisateur_id' => $dirigeant->getKey(),
            'filiale_id' => $this->filialeA->getKey(),
            'attribue_par' => $this->admin->getKey(),
            'attribue_at' => now(),
        ]);

        $utilisateurs = [$this->admin, $dirigeant];
        foreach (['commercial', 'responsable_commercial', 'dg_filiale'] as $role) {
            $utilisateur = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
            $utilisateur->assignRole($role);
            $utilisateurs[] = $utilisateur;
        }

        foreach ($utilisateurs as $utilisateur) {
            $url = URL::temporarySignedRoute(
                'filiales.logo',
                now()->addMinutes(15),
                ['id' => $this->filialeA->getKey()],
            );

            $this->requeteAvec($utilisateur)->get($url)->assertOk();
        }
    }

    public function test_telechargement_du_logo_dune_autre_filiale_est_refuse_403(): void
    {
        $televersement = $this->requeteAvec($this->admin)
            ->post('/api/v1/filiales/'.$this->filialeA->getKey().'/logo', [
                'logo' => $this->imagePngReelle(),
            ]);
        $televersement->assertOk();

        $utilisateurFilialeB = Utilisateur::factory()->create(['filiale_id' => $this->filialeB->getKey()]);
        $utilisateurFilialeB->assignRole('dg_filiale');

        $url = URL::temporarySignedRoute(
            'filiales.logo',
            now()->addMinutes(15),
            ['id' => $this->filialeA->getKey()],
        );

        $this->requeteAvec($utilisateurFilialeB)->get($url)->assertStatus(403);
    }

    public function test_telechargement_logo_introuvable_rend_404_jamais_403(): void
    {
        // Filiale existante mais sans aucun logo televerse.
        $url = URL::temporarySignedRoute(
            'filiales.logo',
            now()->addMinutes(15),
            ['id' => $this->filialeA->getKey()],
        );

        $this->requeteAvec($this->admin)->get($url)->assertStatus(404);
    }

    public function test_telechargement_filiale_introuvable_rend_404_jamais_403(): void
    {
        $url = URL::temporarySignedRoute(
            'filiales.logo',
            now()->addMinutes(15),
            ['id' => 999999],
        );

        $this->requeteAvec($this->admin)->get($url)->assertStatus(404);
    }

    public function test_url_non_signee_est_refusee(): void
    {
        $televersement = $this->requeteAvec($this->admin)
            ->post('/api/v1/filiales/'.$this->filialeA->getKey().'/logo', [
                'logo' => $this->imagePngReelle(),
            ]);
        $televersement->assertOk();

        $this->requeteAvec($this->admin)
            ->get('/api/v1/filiales/'.$this->filialeA->getKey().'/logo')
            ->assertStatus(403);
    }

    public function test_url_signee_expiree_est_refusee(): void
    {
        $televersement = $this->requeteAvec($this->admin)
            ->post('/api/v1/filiales/'.$this->filialeA->getKey().'/logo', [
                'logo' => $this->imagePngReelle(),
            ]);
        $televersement->assertOk();

        $urlExpiree = URL::temporarySignedRoute(
            'filiales.logo',
            Carbon::now()->subMinute(),
            ['id' => $this->filialeA->getKey()],
        );

        $this->requeteAvec($this->admin)
            ->get($urlExpiree)
            ->assertStatus(403);
    }
}
