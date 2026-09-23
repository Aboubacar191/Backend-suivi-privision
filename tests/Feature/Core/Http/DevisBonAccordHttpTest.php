<?php

namespace Tests\Feature\Core\Http;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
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
 * Amendement MOA du 17/09/2026 (docs/decisions.md, derniere ligne) —
 * API-L2.json /devis/{id}/reponse, schema ReponseDevisAvecBonAccord, et
 * extension x-livraison-bon-accord (GET /api/v1/devis/{id}/bon-accord).
 * EF-11.15, ET-09.
 */
class DevisBonAccordHttpTest extends TestCase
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

    private function devisEmis(): Devis
    {
        return Devis::factory()->emis()->create([
            'filiale_id' => $this->filiale->getKey(),
            'piste_id' => $this->piste->getKey(),
        ]);
    }

    /**
     * Fichier avec un CONTENU REEL (pas UploadedFile::fake(), qui truque la
     * detection de type pour le confort des tests) : la regle Laravel
     * 'mimetypes' lit le contenu via finfo, exactement comme en production.
     */
    private function fichierReel(string $contenu, string $nomClient): UploadedFile
    {
        $chemin = tempnam(sys_get_temp_dir(), 'bonaccord_test_');
        file_put_contents($chemin, $contenu);

        return new UploadedFile($chemin, $nomClient, null, null, true);
    }

    private function pdfReel(string $nomClient = 'bon-pour-accord.pdf'): UploadedFile
    {
        return $this->fichierReel("%PDF-1.4\n1 0 obj<< >>\nendobj\ntrailer<< >>\n%%EOF", $nomClient);
    }

    // --- 1. Acceptation avec document ---

    public function test_acceptation_avec_document_est_valide(): void
    {
        $devis = $this->devisEmis();

        $reponseHttp = $this->withHeader('Authorization', 'Bearer '.$this->jeton($this->commercial))
            ->post('/api/v1/devis/'.$devis->getKey().'/reponse', [
                'reponse' => 'accepte',
                'bon_accord' => $this->pdfReel(),
            ]);

        $reponseHttp->assertOk();
        $reponseHttp->assertJsonPath('statut', 'accepte');
        $this->assertNotNull($reponseHttp->json('bon_accord_url'));
        $this->assertNotNull($reponseHttp->json('bon_accord_url_expire_at'));
        $this->assertArrayNotHasKey('bon_accord_path', $reponseHttp->json());

        $devis->refresh();
        $this->assertNotNull($devis->bon_accord_path);
        Storage::disk('local')->assertExists($devis->bon_accord_path);
    }

    // --- 2. Acceptation SANS document reste valide (EF-11.15 : en option) ---

    public function test_acceptation_sans_document_reste_valide(): void
    {
        $devis = $this->devisEmis();

        $reponse = $this->withHeader('Authorization', 'Bearer '.$this->jeton($this->commercial))
            ->postJson('/api/v1/devis/'.$devis->getKey().'/reponse', [
                'reponse' => 'accepte',
            ]);

        $reponse->assertOk();
        $reponse->assertJsonPath('statut', 'accepte');
        $reponse->assertJsonPath('bon_accord_url', null);
        $reponse->assertJsonPath('bon_accord_url_expire_at', null);
        $this->assertArrayNotHasKey('bon_accord_path', $reponse->json());

        $this->assertNull($devis->fresh()->bon_accord_path);
    }

    // --- 3. bon_accord sur un refus -> 422 de forme, sans code metier ---

    public function test_bon_accord_sur_un_refus_est_refuse(): void
    {
        $devis = $this->devisEmis();

        $reponse = $this->withHeader('Authorization', 'Bearer '.$this->jeton($this->commercial))
            ->post('/api/v1/devis/'.$devis->getKey().'/reponse', [
                'reponse' => 'refuse',
                'bon_accord' => $this->pdfReel(),
            ]);

        $reponse->assertStatus(422);
        $this->assertArrayNotHasKey('code', $reponse->json());
        $this->assertArrayHasKey('bon_accord', $reponse->json('errors'));

        $this->assertNull($devis->fresh()->bon_accord_path);
    }

    // --- 4. Fichier > 10 Mo -> refus ---

    public function test_fichier_de_plus_de_10_mo_est_refuse(): void
    {
        $devis = $this->devisEmis();

        $gros = UploadedFile::fake()->create('gros.pdf', 10241, 'application/pdf');

        $reponse = $this->withHeader('Authorization', 'Bearer '.$this->jeton($this->commercial))
            ->post('/api/v1/devis/'.$devis->getKey().'/reponse', [
                'reponse' => 'accepte',
                'bon_accord' => $gros,
            ]);

        $reponse->assertStatus(422);
        $this->assertArrayNotHasKey('code', $reponse->json());
        $this->assertArrayHasKey('bon_accord', $reponse->json('errors'));

        $this->assertNull($devis->fresh()->bon_accord_path);
    }

    // --- 5. Extension qui ment sur le contenu -> refus (detection reelle) ---

    public function test_extension_qui_ment_sur_le_contenu_est_refusee(): void
    {
        $devis = $this->devisEmis();

        $fauxPdf = $this->fichierReel("Ceci n'est pas un PDF, seulement du texte brut.", 'bon-pour-accord.pdf');

        $reponse = $this->withHeader('Authorization', 'Bearer '.$this->jeton($this->commercial))
            ->post('/api/v1/devis/'.$devis->getKey().'/reponse', [
                'reponse' => 'accepte',
                'bon_accord' => $fauxPdf,
            ]);

        $reponse->assertStatus(422);
        $this->assertArrayNotHasKey('code', $reponse->json());
        $this->assertArrayHasKey('bon_accord', $reponse->json('errors'));

        $this->assertNull($devis->fresh()->bon_accord_path);
    }

    // --- 6. Nom de fichier tentant une traversee de repertoire -> neutralise ---

    public function test_nom_de_fichier_avec_traversee_de_repertoire_est_neutralise(): void
    {
        $devis = $this->devisEmis();

        $fichierMalveillant = $this->pdfReel('../../../../etc/passwd.pdf');

        $reponse = $this->withHeader('Authorization', 'Bearer '.$this->jeton($this->commercial))
            ->post('/api/v1/devis/'.$devis->getKey().'/reponse', [
                'reponse' => 'accepte',
                'bon_accord' => $fichierMalveillant,
            ]);

        $reponse->assertOk();

        $devis->refresh();
        $this->assertNotNull($devis->bon_accord_path);

        // Le nom client n'a laisse AUCUNE trace sur le disque : ni '..', ni
        // 'etc/passwd', ni meme le nom 'passwd' quelque part dans le chemin
        // ecrit. Le chemin persiste reste dans l'arborescence attendue.
        $this->assertStringNotContainsString('..', $devis->bon_accord_path);
        $this->assertStringNotContainsString('passwd', $devis->bon_accord_path);
        $this->assertStringStartsWith(
            'bon-accord/'.$this->filiale->getKey().'/'.$devis->getKey().'/',
            $devis->bon_accord_path,
        );

        foreach (Storage::disk('local')->allFiles() as $fichierEcrit) {
            $this->assertStringNotContainsString('..', $fichierEcrit);
            $this->assertStringNotContainsString('passwd', $fichierEcrit);
        }
    }

    // --- Point de livraison signe : GET /api/v1/devis/{id}/bon-accord ---

    public function test_url_signee_permet_de_telecharger_le_document(): void
    {
        $devis = $this->devisEmis();

        $reponse = $this->withHeader('Authorization', 'Bearer '.$this->jeton($this->commercial))
            ->post('/api/v1/devis/'.$devis->getKey().'/reponse', [
                'reponse' => 'accepte',
                'bon_accord' => $this->pdfReel(),
            ]);

        $url = $reponse->json('bon_accord_url');
        $this->assertNotNull($url);

        // SEC-L4-01 : le point de livraison exige desormais 'auth:sanctum'
        // EN PLUS de 'signed' — l'appel authentifie remplace le lien nu.
        $telechargement = $this->withHeader('Authorization', 'Bearer '.$this->jeton($this->commercial))
            ->get($url);

        $telechargement->assertOk();
        $telechargement->assertHeader('Content-Disposition');
        $this->assertStringContainsString('attachment', $telechargement->headers->get('Content-Disposition'));
        $this->assertStringContainsString(
            'bon-pour-accord-devis-'.$devis->getKey(),
            $telechargement->headers->get('Content-Disposition'),
        );
    }

    public function test_url_signee_avec_signature_alteree_est_refusee(): void
    {
        $devis = $this->devisEmis();

        $reponse = $this->withHeader('Authorization', 'Bearer '.$this->jeton($this->commercial))
            ->post('/api/v1/devis/'.$devis->getKey().'/reponse', [
                'reponse' => 'accepte',
                'bon_accord' => $this->pdfReel(),
            ]);

        $url = $reponse->json('bon_accord_url');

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
        $devis = $this->devisEmis();

        $reponse = $this->withHeader('Authorization', 'Bearer '.$this->jeton($this->commercial))
            ->post('/api/v1/devis/'.$devis->getKey().'/reponse', [
                'reponse' => 'accepte',
                'bon_accord' => $this->pdfReel(),
            ]);

        $this->assertTrue($reponse->status() === 200);

        $devis->refresh();

        // On genere nous-memes une URL DEJA EXPIREE, pour ne pas dependre
        // d'un sleep() de 15 minutes dans la suite de tests.
        $urlExpiree = URL::temporarySignedRoute(
            'devis.bon-accord',
            Carbon::now()->subMinute(),
            ['id' => $devis->getKey()],
        );

        // SEC-L4-01 : meme remarque — une URL expiree reste refusee (403)
        // meme pour un appelant authentifie.
        $this->withHeader('Authorization', 'Bearer '.$this->jeton($this->commercial))
            ->get($urlExpiree)
            ->assertStatus(403);
    }

    /**
     * SEC-L4-01 (mission dev-backend) — LA PREUVE EXIGEE DE LA MISSION.
     * Une URL signee VALIDE pour un devis de la filiale A, appelee avec le
     * jeton d'un utilisateur de la filiale B, doit etre refusee. AVANT LE
     * CORRECTIF, cette meme sequence rendait 200 : 'auth:sanctum' n'etait
     * pas pose sur la route, Auth::user() valait donc null, ce qui
     * desactivait Modules\Core\Models\Scopes\FiltragePerimetreFiliale
     * (RGL0-05) et laissait Devis::query()->find($id) rendre le devis de la
     * filiale A a n'importe qui. La mesure de ce basculement (200 -> 404)
     * est rapportee dans le rapport de livraison de la mission, pas dans ce
     * commentaire : elle n'est pas rejouable par ce fichier seul, puisque
     * la route est maintenant corrigee.
     *
     * 404 ET NON 403 : un 403 confirmerait a l'appelant hors perimetre que
     * ce devis existe.
     */
    public function test_telechargement_refuse_pour_devis_dune_autre_filiale_meme_avec_url_signee_valide(): void
    {
        $devis = $this->devisEmis();
        $devis->forceFill([
            'statut' => 'accepte',
            'date_acceptation' => now(),
            'bon_accord_path' => 'bon-accord/'.$this->filiale->getKey().'/'.$devis->getKey().'/preuve.pdf',
        ])->save();
        Storage::disk('local')->put($devis->bon_accord_path, "%PDF-1.4\n1 0 obj<< >>\nendobj\ntrailer<< >>\n%%EOF");

        // L'URL signee est generee ici DIRECTEMENT (comme le ferait
        // DevisResource pour un appelant legitime de la filiale A) : elle
        // est donc VALIDE, non expiree, et cible un devis qui porte bien un
        // bon_accord_path. Les trois autres controles sont donc satisfaits
        // par construction ; seul le quatrieme (cloisonnement par filiale)
        // est sous test ici.
        $url = URL::temporarySignedRoute(
            'devis.bon-accord',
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
     * x-livraison-bon-accord.controle_au_moment_de_la_generation) : le
     * point de livraison n'est protege QUE par la signature (aucun Global
     * Scope n'y est applicable, Auth::user() y vaut toujours null). La
     * garantie de cloisonnement se joue donc entierement AVANT, au moment
     * ou l'URL est GENEREE : ce test verifie qu'un appelant d'une autre
     * filiale ne peut MEME PAS obtenir cette URL, puisque le Global Scope
     * de Modules\Core\Models\Scopes\FiltragePerimetreFiliale rend le devis
     * introuvable (404) des la lecture de l'en-tete — bien avant toute
     * question de signature.
     */
    public function test_generation_de_lurl_est_impossible_pour_un_devis_dune_autre_filiale(): void
    {
        // Le devis A (avec document) et l'acteur B sont crees directement,
        // SANS passer par une premiere requete HTTP authentifiee comme
        // commercial A : Illuminate\Auth\RequestGuard memoise le premier
        // utilisateur resolu pour toute la duree du test (meme convention
        // que tests/Feature/Core/Http/CloisonnementL2HttpTest.php, qui crее
        // ses ressources « frontiere » sans jamais s'authentifier deux fois
        // avec des jetons differents dans la meme methode).
        $devis = $this->devisEmis();
        $devis->forceFill([
            'statut' => 'accepte',
            'date_acceptation' => now(),
            'bon_accord_path' => 'bon-accord/'.$this->filiale->getKey().'/'.$devis->getKey().'/preuve.pdf',
        ])->save();

        $autreGroupe = Groupe::factory()->create();
        $autreFiliale = Filiale::factory()->for($autreGroupe)->create();
        $autreCommercial = Utilisateur::factory()->create(['filiale_id' => $autreFiliale->getKey()]);
        $autreCommercial->assignRole('commercial');

        $reponse = $this->withHeader('Authorization', 'Bearer '.$this->jeton($autreCommercial))
            ->getJson('/api/v1/devis/'.$devis->getKey());

        $reponse->assertStatus(404);
    }

    // --- Non-exposition de bon_accord_path sur tout le parcours ---

    public function test_bon_accord_path_najamais_expose_dans_aucune_reponse(): void
    {
        $devis = $this->devisEmis();

        $reponseAcceptation = $this->withHeader('Authorization', 'Bearer '.$this->jeton($this->commercial))
            ->post('/api/v1/devis/'.$devis->getKey().'/reponse', [
                'reponse' => 'accepte',
                'bon_accord' => $this->pdfReel(),
            ]);

        $reponseAcceptation->assertOk();

        $reponseLecture = $this->withHeader('Authorization', 'Bearer '.$this->jeton($this->commercial))
            ->getJson('/api/v1/devis/'.$devis->getKey());

        $reponseLecture->assertOk();

        foreach ([$reponseAcceptation, $reponseLecture] as $reponseHttp) {
            $corps = $reponseHttp->json();
            $this->assertArrayNotHasKey('bon_accord_path', $corps);

            $corpsBrut = $reponseHttp->getContent();
            $this->assertStringNotContainsString('bon-accord/', $corpsBrut);
            $this->assertStringNotContainsString((string) $devis->fresh()->bon_accord_path, $corpsBrut);
        }
    }
}
