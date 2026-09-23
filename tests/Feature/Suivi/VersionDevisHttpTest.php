<?php

namespace Tests\Feature\Suivi;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Modules\Core\Models\Devis;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Groupe;
use Modules\Core\Models\ModuleFiliale;
use Modules\Core\Models\Piste;
use Modules\Core\Models\Utilisateur;
use Modules\Suivi\Models\LigneDevis;
use Tests\Support\CreeLesRoles;
use Tests\TestCase;

/**
 * Mission BACKEND-L4b — couche HTTP du versionnement : POST
 * /suivi/devis/{id}/version. API-L4, RG-14, RG-33.
 */
class VersionDevisHttpTest extends TestCase
{
    use CreeLesRoles;
    use RefreshDatabase;

    private Groupe $groupe;

    private Filiale $filialeA;

    private Filiale $filialeB;

    protected function setUp(): void
    {
        parent::setUp();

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

    private function devisFigeAvecPorteur(Filiale $filiale, Utilisateur $porteur): Devis
    {
        $piste = Piste::factory()->create(['filiale_id' => $filiale->getKey(), 'porteur_id' => $porteur->getKey()]);

        // ADR-L4-05 : creer en brouillon puis basculer — le trigger
        // trg_ligne_devis_immuable refuse une ecriture de ligne sur un
        // devis deja fige.
        $devis = Devis::factory()->for($piste)->create([
            'filiale_id' => $filiale->getKey(),
            'statut' => 'brouillon',
            'created_by' => $porteur->getKey(),
            'total_ht' => 100_000,
        ]);

        LigneDevis::factory()->for($devis, 'devis')->create([
            'filiale_id' => $filiale->getKey(),
            'total_ht' => 100_000,
        ]);

        $devis->numero = 'ABJ-DEV-2026-0099';
        $devis->statut = 'valide';
        $devis->save();

        return $devis;
    }

    public function test_post_version_module_suivi_inactif_rend_404_jamais_403(): void
    {
        $filiale = Filiale::factory()->for($this->groupe)->create();
        $commercial = Utilisateur::factory()->create(['filiale_id' => $filiale->getKey()]);
        $commercial->assignRole('commercial');
        $devis = $this->devisFigeAvecPorteur($filiale, $commercial);

        $reponse = $this->requeteAvec($commercial)->postJson('/api/v1/suivi/devis/'.$devis->getKey().'/version');

        $reponse->assertStatus(404);
    }

    public function test_post_version_cas_nominal_cree_un_nouveau_devis_brouillon(): void
    {
        $commercial = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $commercial->assignRole('commercial');
        $devis = $this->devisFigeAvecPorteur($this->filialeA, $commercial);

        $reponse = $this->requeteAvec($commercial)->postJson('/api/v1/suivi/devis/'.$devis->getKey().'/version');

        $reponse->assertStatus(201);
        $reponse->assertJsonPath('statut', 'brouillon');
        $reponse->assertJsonPath('numero', null);
        $reponse->assertJsonPath('parent_id', $devis->getKey());
        $reponse->assertJsonPath('version', 2);
        $this->assertNotSame($devis->getKey(), $reponse->json('id'));

        $devis->refresh();
        $this->assertSame('remplace', $devis->statut);
    }

    public function test_post_version_corps_non_vide_rend_422_sans_code(): void
    {
        $commercial = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $commercial->assignRole('commercial');
        $devis = $this->devisFigeAvecPorteur($this->filialeA, $commercial);

        $reponse = $this->requeteAvec($commercial)->postJson('/api/v1/suivi/devis/'.$devis->getKey().'/version', ['numero' => 'X']);

        $reponse->assertStatus(422);
        $reponse->assertJsonMissingPath('code');
    }

    public function test_post_version_refuse_pour_un_commercial_non_auteur(): void
    {
        $auteur = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $auteur->assignRole('commercial');
        $devis = $this->devisFigeAvecPorteur($this->filialeA, $auteur);

        $autreCommercial = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $autreCommercial->assignRole('commercial');

        $reponse = $this->requeteAvec($autreCommercial)->postJson('/api/v1/suivi/devis/'.$devis->getKey().'/version');

        $reponse->assertStatus(403);
    }

    public function test_post_version_refuse_pour_un_dirigeant_groupe(): void
    {
        $auteur = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $auteur->assignRole('commercial');
        $devis = $this->devisFigeAvecPorteur($this->filialeA, $auteur);

        $dirigeant = Utilisateur::factory()->compteGroupe()->create();
        $dirigeant->assignRole('dirigeant_groupe');

        $reponse = $this->requeteAvec($dirigeant, $this->filialeA->getKey())
            ->postJson('/api/v1/suivi/devis/'.$devis->getKey().'/version');

        $reponse->assertStatus(403);
    }

    public function test_post_version_cloisonnement_par_filiale_rend_404(): void
    {
        $auteurA = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $auteurA->assignRole('commercial');
        $devisA = $this->devisFigeAvecPorteur($this->filialeA, $auteurA);

        $dgB = Utilisateur::factory()->create(['filiale_id' => $this->filialeB->getKey()]);
        $dgB->assignRole('dg_filiale');

        $reponse = $this->requeteAvec($dgB)->postJson('/api/v1/suivi/devis/'.$devisA->getKey().'/version');

        $reponse->assertStatus(404);
    }

    /**
     * RG-14/RG-33 — un devis encore MODIFIABLE (brouillon) ne se
     * versionne pas : il se corrige par PUT des lignes.
     */
    public function test_post_version_refuse_un_devis_encore_brouillon(): void
    {
        $commercial = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $commercial->assignRole('commercial');
        $piste = Piste::factory()->create(['filiale_id' => $this->filialeA->getKey(), 'porteur_id' => $commercial->getKey()]);
        $devis = Devis::factory()->for($piste)->create([
            'filiale_id' => $this->filialeA->getKey(),
            'statut' => 'brouillon',
            'created_by' => $commercial->getKey(),
        ]);

        $reponse = $this->requeteAvec($commercial)->postJson('/api/v1/suivi/devis/'.$devis->getKey().'/version');

        $reponse->assertStatus(409);
        $reponse->assertJsonPath('code', 'devis_non_modifiable');
    }

    public function test_post_version_refuse_une_source_deja_remplacee(): void
    {
        $commercial = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $commercial->assignRole('commercial');
        $devis = $this->devisFigeAvecPorteur($this->filialeA, $commercial);
        $devis->statut = 'remplace';
        $devis->save();

        $reponse = $this->requeteAvec($commercial)->postJson('/api/v1/suivi/devis/'.$devis->getKey().'/version');

        $reponse->assertStatus(409);
        $reponse->assertJsonPath('code', 'devis_non_modifiable');
    }
}
