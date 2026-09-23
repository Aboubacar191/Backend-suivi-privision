<?php

namespace Tests\Feature\Core\Http;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Modules\Core\Models\Devis;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Groupe;
use Modules\Core\Models\Piste;
use Modules\Core\Models\Tiers;
use Modules\Core\Models\Utilisateur;
use Tests\Support\CreeLesRoles;
use Tests\TestCase;

/**
 * L4d-1 — fermeture de la fuite de chemin de systeme de fichiers
 * core.devis.pdf_path (ET-09, ADR-L4-07, ARB-L4-01 EXECUTE). API-L4.json,
 * extension x-livraison-pdf ; API-L2.json components.schemas.Devis
 * (pdf_url / pdf_url_expire_at). Sur le modele EXACT de
 * tests\Feature\Core\Http\DevisBonAccordHttpTest.php — meme structure, meme
 * niveau de controle, applique cette fois a GET /api/v1/devis/{id}/pdf et
 * a la propriete pdf_url de DevisResource.
 *
 * La generation du PDF (POST /suivi/devis/{id}/pdf, dompdf) est HORS
 * PERIMETRE de cette tranche (L4d-2) : pdf_path est ecrit ici DIRECTEMENT
 * par forceFill(), en dehors de tout service 'Modules\Suivi\', pour simuler
 * l'etat "un PDF existe deja" sans presumer de la maniere dont il sera
 * genere.
 */
class DevisPdfHttpTest extends TestCase
{
    use CreeLesRoles;
    use RefreshDatabase;

    private Filiale $filiale;

    private Utilisateur $commercial;

    private Piste $piste;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');

        $this->creeLesRoles();

        $groupe = Groupe::factory()->create();
        $this->filiale = Filiale::factory()->for($groupe)->create();
        $this->commercial = Utilisateur::factory()->create(['filiale_id' => $this->filiale->getKey()]);
        $this->commercial->assignRole('commercial');
        $tiers = Tiers::factory()->create(['filiale_id' => $this->filiale->getKey()]);
        $this->piste = Piste::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'tiers_id' => $tiers->getKey(),
            'porteur_id' => $this->commercial->getKey(),
            'statut' => 'negociation',
        ]);
    }

    private function jeton(Utilisateur $utilisateur): string
    {
        return $utilisateur->createToken('api')->plainTextToken;
    }

    /**
     * Cree un devis VALIDE, numerote, et ecrit un faux fichier PDF sur le
     * disque prive 'local' a l'emplacement que pdf_path designe — exactement
     * ce que ferait Modules\Suivi\Services\GenerationPdfDevis (L4d-2, hors
     * perimetre ici). Le chemin est ecrit par forceFill() DEPUIS le test
     * (namespace Tests\), pas depuis un service 'Modules\Suivi\' : le garde
     * CTRL-L4-B de tests/TestCase.php ne s'applique donc pas (il n'agit que
     * sur les ecritures emises depuis 'Modules\Suivi\').
     */
    private function devisAvecPdf(): Devis
    {
        $devis = Devis::factory()->emis()->create([
            'filiale_id' => $this->filiale->getKey(),
            'piste_id' => $this->piste->getKey(),
            'statut' => 'valide',
            'numero' => 'ABJ-DEV-2026-0001',
        ]);

        $chemin = sprintf('devis-pdf/%d/%d/preuve.pdf', $this->filiale->getKey(), $devis->getKey());
        Storage::disk('local')->put($chemin, "%PDF-1.4\n1 0 obj<< >>\nendobj\ntrailer<< >>\n%%EOF");

        $devis->forceFill(['pdf_path' => $chemin])->save();

        return $devis->refresh();
    }

    // --- Publication de pdf_url / pdf_url_expire_at par DevisResource ---

    public function test_devis_avec_pdf_publie_une_url_signee(): void
    {
        $devis = $this->devisAvecPdf();

        $reponse = $this->withHeader('Authorization', 'Bearer '.$this->jeton($this->commercial))
            ->getJson('/api/v1/devis/'.$devis->getKey());

        $reponse->assertOk();
        $this->assertNotNull($reponse->json('pdf_url'));
        $this->assertNotNull($reponse->json('pdf_url_expire_at'));
        $this->assertArrayNotHasKey('pdf_path', $reponse->json());
    }

    public function test_devis_sans_pdf_publie_une_url_nulle(): void
    {
        $devis = Devis::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'piste_id' => $this->piste->getKey(),
        ]);

        $reponse = $this->withHeader('Authorization', 'Bearer '.$this->jeton($this->commercial))
            ->getJson('/api/v1/devis/'.$devis->getKey());

        $reponse->assertOk();
        $reponse->assertJsonPath('pdf_url', null);
        $reponse->assertJsonPath('pdf_url_expire_at', null);
        $this->assertArrayNotHasKey('pdf_path', $reponse->json());
    }

    // --- Point de livraison signe : GET /api/v1/devis/{id}/pdf ---

    public function test_url_signee_permet_de_telecharger_le_pdf(): void
    {
        $devis = $this->devisAvecPdf();

        $reponse = $this->withHeader('Authorization', 'Bearer '.$this->jeton($this->commercial))
            ->getJson('/api/v1/devis/'.$devis->getKey());

        $url = $reponse->json('pdf_url');
        $this->assertNotNull($url);

        // SEC-L4-01 : le point de livraison exige desormais 'auth:sanctum'
        // EN PLUS de 'signed' — l'appel authentifie remplace le lien nu.
        $telechargement = $this->withHeader('Authorization', 'Bearer '.$this->jeton($this->commercial))
            ->get($url);

        $telechargement->assertOk();
        $telechargement->assertHeader('Content-Disposition');
        $this->assertStringContainsString('attachment', $telechargement->headers->get('Content-Disposition'));
        $this->assertStringContainsString($devis->numero, $telechargement->headers->get('Content-Disposition'));
    }

    public function test_url_signee_avec_signature_alteree_est_refusee(): void
    {
        $devis = $this->devisAvecPdf();

        $reponse = $this->withHeader('Authorization', 'Bearer '.$this->jeton($this->commercial))
            ->getJson('/api/v1/devis/'.$devis->getKey());

        $url = $reponse->json('pdf_url');

        // On modifie un caractere de la signature : la requete ne doit plus
        // passer ValidateSignature (403), quel que soit le reste de l'URL.
        // Le caractere de remplacement est choisi different du caractere
        // d'origine (et non fixe a "0") pour garantir une alteration reelle,
        // meme quand le premier caractere hexadecimal de la signature vaut
        // deja "0" (BUG-L3-02).
        $urlAlteree = preg_replace_callback(
            '/signature=([0-9a-f])/i',
            fn (array $correspondance): string => 'signature='.($correspondance[1] === '0' ? '1' : '0'),
            $url,
            1,
        );
        $this->assertNotSame($url, $urlAlteree);

        // SEC-L4-01 : 'auth:sanctum' s'ajoute a 'signed', il ne le
        // remplace pas — une signature alteree reste refusee (403) meme
        // pour un appelant authentifie et legitime.
        $this->withHeader('Authorization', 'Bearer '.$this->jeton($this->commercial))
            ->get($urlAlteree)
            ->assertStatus(403);
    }

    public function test_url_signee_expiree_est_refusee(): void
    {
        $devis = $this->devisAvecPdf();

        // On genere nous-memes une URL DEJA EXPIREE, pour ne pas dependre
        // d'un sleep() de 15 minutes dans la suite de tests.
        $urlExpiree = URL::temporarySignedRoute(
            'devis.pdf',
            Carbon::now()->subMinute(),
            ['id' => $devis->getKey()],
        );

        // SEC-L4-01 : meme remarque — une URL expiree reste refusee (403)
        // meme pour un appelant authentifie.
        $this->withHeader('Authorization', 'Bearer '.$this->jeton($this->commercial))
            ->get($urlExpiree)
            ->assertStatus(403);
    }

    public function test_devis_sans_pdf_path_est_refuse_a_la_livraison(): void
    {
        $devis = Devis::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'piste_id' => $this->piste->getKey(),
        ]);

        $url = URL::temporarySignedRoute('devis.pdf', now()->addMinutes(15), ['id' => $devis->getKey()]);

        // SEC-L4-01 : la route exige desormais 'auth:sanctum' ; sans lui la
        // requete rendrait 401 avant meme d'atteindre le controleur.
        $this->withHeader('Authorization', 'Bearer '.$this->jeton($this->commercial))
            ->get($url)
            ->assertStatus(404);
    }

    /**
     * SEC-L4-01 (mission dev-backend) — LA PREUVE EXIGEE DE LA MISSION.
     * Meme test que son homonyme de DevisBonAccordHttpTest, applique cette
     * fois au point de livraison du PDF : une URL signee VALIDE pour un
     * devis de la filiale A, appelee avec le jeton d'un utilisateur de la
     * filiale B, doit etre refusee. AVANT LE CORRECTIF, cette sequence
     * rendait 200 pour la meme raison exacte : 'auth:sanctum' absent de la
     * route -> Auth::user() null -> Global Scope desactive (RGL0-05) ->
     * Devis::query()->find($id) rendait le devis de la filiale A a
     * n'importe qui. 404 ET NON 403 : un 403 confirmerait a l'appelant hors
     * perimetre que ce devis existe.
     */
    public function test_telechargement_refuse_pour_devis_dune_autre_filiale_meme_avec_url_signee_valide(): void
    {
        $devis = $this->devisAvecPdf();

        // L'URL signee est generee ici DIRECTEMENT (comme le ferait
        // DevisResource pour un appelant legitime de la filiale A) : elle
        // est donc VALIDE, non expiree, et cible un devis qui porte bien un
        // pdf_path. Les trois autres controles sont donc satisfaits par
        // construction ; seul le quatrieme (cloisonnement par filiale) est
        // sous test ici.
        $url = URL::temporarySignedRoute(
            'devis.pdf',
            now()->addMinutes(15),
            ['id' => $devis->getKey()],
        );

        $autreGroupe = Groupe::factory()->create();
        $autreFiliale = Filiale::factory()->for($autreGroupe)->create();
        $autreCommercial = Utilisateur::factory()->create(['filiale_id' => $autreFiliale->getKey()]);
        $autreCommercial->assignRole('commercial');

        $reponse = $this->withHeader('Authorization', 'Bearer '.$this->jeton($autreCommercial))
            ->get($url);

        $reponse->assertStatus(404);
    }

    /**
     * « URL signee d'un devis d'une autre filiale » (mission dev-backend,
     * x-livraison-pdf.controles) : le point de livraison n'est protege QUE
     * par la signature (aucun Global Scope n'y est applicable, Auth::user()
     * y vaut toujours null). La garantie de cloisonnement se joue donc
     * entierement AVANT, au moment ou l'URL est GENEREE : ce test verifie
     * qu'un appelant d'une autre filiale ne peut MEME PAS obtenir cette URL,
     * puisque le Global Scope de
     * Modules\Core\Models\Scopes\FiltragePerimetreFiliale rend le devis
     * introuvable (404) des la lecture de l'en-tete — bien avant toute
     * question de signature. Meme convention exacte que le test homonyme de
     * DevisBonAccordHttpTest.
     */
    public function test_generation_de_lurl_est_impossible_pour_un_devis_dune_autre_filiale(): void
    {
        $devis = $this->devisAvecPdf();

        $autreGroupe = Groupe::factory()->create();
        $autreFiliale = Filiale::factory()->for($autreGroupe)->create();
        $autreCommercial = Utilisateur::factory()->create(['filiale_id' => $autreFiliale->getKey()]);
        $autreCommercial->assignRole('commercial');

        $reponse = $this->withHeader('Authorization', 'Bearer '.$this->jeton($autreCommercial))
            ->getJson('/api/v1/devis/'.$devis->getKey());

        $reponse->assertStatus(404);
    }

    // --- Non-exposition de pdf_path sur tout le parcours ---

    public function test_pdf_path_najamais_expose_dans_aucune_reponse(): void
    {
        $devis = $this->devisAvecPdf();

        $reponseLecture = $this->withHeader('Authorization', 'Bearer '.$this->jeton($this->commercial))
            ->getJson('/api/v1/devis/'.$devis->getKey());

        $reponseLecture->assertOk();

        $reponseListe = $this->withHeader('Authorization', 'Bearer '.$this->jeton($this->commercial))
            ->getJson('/api/v1/devis');

        $reponseListe->assertOk();

        foreach ([$reponseLecture, $reponseListe] as $reponseHttp) {
            $corps = $reponseHttp->json();
            $corpsBrut = $reponseHttp->getContent();
            $this->assertStringNotContainsString($devis->pdf_path, $corpsBrut);
            $this->assertStringNotContainsString('"pdf_path"', $corpsBrut);
        }
    }

    /**
     * ET-09/ADR-L4-07 : pdf_path ne fuit pas non plus par un canal d'erreur
     * (404, 403). Une fuite par le canal d'erreur serait la meme fuite que
     * celle que cette tranche ferme.
     */
    public function test_pdf_path_najamais_expose_dans_un_corps_derreur(): void
    {
        $devis = $this->devisAvecPdf();

        $urlExpiree = URL::temporarySignedRoute(
            'devis.pdf',
            Carbon::now()->subMinute(),
            ['id' => $devis->getKey()],
        );

        // SEC-L4-01 : la route exige desormais 'auth:sanctum' ; sans lui la
        // requete rendrait 401 avant meme d'atteindre ValidateSignature.
        $reponseExpiree = $this->withHeader('Authorization', 'Bearer '.$this->jeton($this->commercial))
            ->get($urlExpiree);
        $reponseExpiree->assertStatus(403);
        $this->assertStringNotContainsString($devis->pdf_path, $reponseExpiree->getContent());
        $this->assertStringNotContainsString('"pdf_path"', $reponseExpiree->getContent());

        $devisSansPdf = Devis::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'piste_id' => $this->piste->getKey(),
        ]);
        $urlSansPdf = URL::temporarySignedRoute('devis.pdf', now()->addMinutes(15), ['id' => $devisSansPdf->getKey()]);

        $reponse404 = $this->withHeader('Authorization', 'Bearer '.$this->jeton($this->commercial))
            ->get($urlSansPdf);
        $reponse404->assertStatus(404);
        $this->assertStringNotContainsString('pdf_path', $reponse404->getContent());
    }
}
