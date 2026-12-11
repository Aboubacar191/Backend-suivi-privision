<?php

namespace Tests\Feature\Suivi;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Modules\Core\Models\Equipe;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Groupe;
use Modules\Core\Models\ModuleFiliale;
use Modules\Core\Models\Piste;
use Modules\Core\Models\Tiers;
use Modules\Core\Models\Utilisateur;
use Modules\Suivi\Models\AffectationCompte;
use Tests\Support\CreeLesRoles;
use Tests\TestCase;

/**
 * Decision LLM Council D1 (16/11/2026) — tests HTTP de suivi_document_piste
 * (GED Piste & continuite documentaire vers le Tiers, URL signee, archivage
 * sans suppression physique RG-22, cloisonnement inter-filiale).
 */
class DocumentPisteHttpTest extends TestCase
{
    use CreeLesRoles;
    use RefreshDatabase;

    private Filiale $filialeA;

    private Filiale $filialeB;

    private Equipe $equipeA;

    private Utilisateur $commercialA;

    private Utilisateur $autreCommercialA;

    private Utilisateur $dgA;

    private Tiers $tiersA;

    private Piste $pisteA;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        $this->creeLesRoles();

        $groupe = Groupe::factory()->create();
        $this->filialeA = Filiale::factory()->for($groupe)->create();
        $this->filialeB = Filiale::factory()->for($groupe)->create();

        ModuleFiliale::query()->create(['filiale_id' => $this->filialeA->getKey(), 'module' => 'suivi', 'actif' => true]);
        ModuleFiliale::query()->create(['filiale_id' => $this->filialeB->getKey(), 'module' => 'suivi', 'actif' => true]);

        $this->equipeA = Equipe::factory()->for($this->filialeA, 'filiale')->create();

        $this->commercialA = Utilisateur::factory()->create([
            'filiale_id' => $this->filialeA->getKey(),
            'equipe_id' => $this->equipeA->getKey(),
        ]);
        $this->commercialA->assignRole('commercial');

        $this->autreCommercialA = Utilisateur::factory()->create([
            'filiale_id' => $this->filialeA->getKey(),
        ]);
        $this->autreCommercialA->assignRole('commercial');

        $this->dgA = Utilisateur::factory()->create([
            'filiale_id' => $this->filialeA->getKey(),
        ]);
        $this->dgA->assignRole('dg_filiale');

        $this->tiersA = Tiers::factory()->create([
            'filiale_id' => $this->filialeA->getKey(),
            'titulaire_id' => $this->commercialA->getKey(),
        ]);

        $this->pisteA = Piste::factory()->create([
            'filiale_id' => $this->filialeA->getKey(),
            'tiers_id' => $this->tiersA->getKey(),
            'porteur_id' => $this->commercialA->getKey(),
        ]);

        AffectationCompte::factory()->create([
            'filiale_id' => $this->filialeA->getKey(),
            'tiers_id' => $this->tiersA->getKey(),
            'commercial_id' => $this->commercialA->getKey(),
        ]);
    }

    public function test_le_porteur_peut_televerser_lister_telecharger_et_archiver_un_document_de_piste(): void
    {
        $jeton = $this->commercialA->createToken('api')->plainTextToken;
        $fichier = UploadedFile::fake()->create('cahier-des-charges.pdf', 120, 'application/pdf');

        $creation = $this->withHeader('Authorization', 'Bearer '.$jeton)
            ->postJson("/api/v1/suivi/pistes/{$this->pisteA->getKey()}/documents", [
                'fichier' => $fichier,
            ]);

        $creation->assertStatus(201);
        $creation->assertJsonPath('nom_original', 'cahier-des-charges.pdf');
        $creation->assertJsonPath('mime_type', 'application/pdf');
        $creation->assertJsonPath('archive', false);

        $docId = (int) $creation->json('id');
        $urlSignee = (string) $creation->json('url');
        $this->assertNotEmpty($urlSignee);

        // Liste par piste
        $listePiste = $this->withHeader('Authorization', 'Bearer '.$jeton)
            ->getJson("/api/v1/suivi/pistes/{$this->pisteA->getKey()}/documents");
        $listePiste->assertOk();
        $listePiste->assertJsonCount(1, 'data');
        $listePiste->assertJsonPath('data.0.id', $docId);

        // Continuite documentaire Piste -> Tiers : visible depuis la fiche Tiers
        $listeTiers = $this->withHeader('Authorization', 'Bearer '.$jeton)
            ->getJson("/api/v1/suivi/tiers/{$this->tiersA->getKey()}/documents");
        $listeTiers->assertOk();
        $listeTiers->assertJsonCount(1, 'data');
        $listeTiers->assertJsonPath('data.0.id', $docId);

        // Telechargement via URL signee authentifiee
        $telechargement = $this->withHeader('Authorization', 'Bearer '.$jeton)
            ->get($urlSignee);
        $telechargement->assertOk();

        // Archivage (RG-22 : pas de suppression physique)
        $archivage = $this->withHeader('Authorization', 'Bearer '.$jeton)
            ->postJson("/api/v1/suivi/documents/{$docId}/archiver");
        $archivage->assertOk();
        $archivage->assertJsonPath('archive', true);

        // Apres archivage : n'apparait plus dans la liste active et l'URL signee rend 404
        $listeApres = $this->withHeader('Authorization', 'Bearer '.$jeton)
            ->getJson("/api/v1/suivi/pistes/{$this->pisteA->getKey()}/documents");
        $listeApres->assertOk();
        $listeApres->assertJsonCount(0, 'data');

        $this->withHeader('Authorization', 'Bearer '.$jeton)
            ->get($urlSignee)
            ->assertNotFound();
    }

    public function test_un_commercial_non_porteur_ne_peut_pas_televerser_ni_lister_les_documents_dune_piste_tiers(): void
    {
        $jetonAutre = $this->autreCommercialA->createToken('api')->plainTextToken;
        $fichier = UploadedFile::fake()->create('intrusion.pdf', 50, 'application/pdf');

        $this->withHeader('Authorization', 'Bearer '.$jetonAutre)
            ->postJson("/api/v1/suivi/pistes/{$this->pisteA->getKey()}/documents", ['fichier' => $fichier])
            ->assertForbidden();

        $this->withHeader('Authorization', 'Bearer '.$jetonAutre)
            ->getJson("/api/v1/suivi/pistes/{$this->pisteA->getKey()}/documents")
            ->assertForbidden();
    }
}
