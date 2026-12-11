<?php

namespace Tests\Feature\Suivi;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Groupe;
use Modules\Core\Models\ModuleFiliale;
use Modules\Core\Models\Utilisateur;
use Modules\Suivi\Models\TexteType;
use Tests\Support\CreeLesRoles;
use Tests\TestCase;

/**
 * Mission dev-backend (ecran 96 « Textes types ») — CRUD complet de
 * suivi_texte_type. GET/POST /suivi/referentiels/textes-types, PATCH/DELETE
 * /suivi/referentiels/textes-types/{id}.
 */
class TexteTypeHttpTest extends TestCase
{
    use CreeLesRoles;
    use RefreshDatabase;

    private Filiale $filialeA;

    private Filiale $filialeB;

    private Utilisateur $dgFiliale;

    protected function setUp(): void
    {
        parent::setUp();

        $this->creeLesRoles();

        $groupe = Groupe::factory()->create();
        $this->filialeA = Filiale::factory()->for($groupe)->create();
        $this->filialeB = Filiale::factory()->for($groupe)->create();

        $this->activerModuleSuivi($this->filialeA);
        $this->activerModuleSuivi($this->filialeB);

        $this->dgFiliale = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $this->dgFiliale->assignRole('dg_filiale');
    }

    private function activerModuleSuivi(Filiale $filiale): void
    {
        ModuleFiliale::query()->create(['filiale_id' => $filiale->getKey(), 'module' => 'suivi', 'actif' => true]);
    }

    private function requeteAvec(Utilisateur $utilisateur): static
    {
        Auth::forgetGuards();

        return $this->withHeader('Authorization', 'Bearer '.$utilisateur->createToken('api')->plainTextToken);
    }

    public function test_creation_est_valide_pour_un_dg_filiale(): void
    {
        $reponse = $this->requeteAvec($this->dgFiliale)
            ->postJson('/api/v1/suivi/referentiels/textes-types', [
                'cle' => 'conditions_paiement',
                'contenu' => 'Paiement a 30 jours fin de mois.',
            ]);

        $reponse->assertStatus(201);
        $reponse->assertJsonPath('cle', 'conditions_paiement');
        $reponse->assertJsonPath('contenu', 'Paiement a 30 jours fin de mois.');
        $this->assertArrayNotHasKey('filiale_id', $reponse->json());

        $ligne = TexteType::withoutGlobalScopes()->where('cle', 'conditions_paiement')->first();
        $this->assertNotNull($ligne);
        $this->assertSame($this->filialeA->getKey(), $ligne->filiale_id);
    }

    public function test_creation_refusee_a_un_commercial(): void
    {
        $commercial = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $commercial->assignRole('commercial');

        $reponse = $this->requeteAvec($commercial)
            ->postJson('/api/v1/suivi/referentiels/textes-types', [
                'cle' => 'conditions_paiement',
                'contenu' => 'Paiement a 30 jours fin de mois.',
            ]);

        $reponse->assertStatus(403);
    }

    public function test_creation_refusee_pour_cle_au_mauvais_format(): void
    {
        $reponse = $this->requeteAvec($this->dgFiliale)
            ->postJson('/api/v1/suivi/referentiels/textes-types', [
                'cle' => 'Conditions Paiement',
                'contenu' => 'Texte.',
            ]);

        $reponse->assertStatus(422);
        $this->assertArrayHasKey('cle', $reponse->json('errors'));
    }

    public function test_doublon_de_cle_dans_la_meme_filiale_rend_409(): void
    {
        TexteType::factory()->create([
            'filiale_id' => $this->filialeA->getKey(),
            'cle' => 'conditions_paiement',
        ]);

        $reponse = $this->requeteAvec($this->dgFiliale)
            ->postJson('/api/v1/suivi/referentiels/textes-types', [
                'cle' => 'conditions_paiement',
                'contenu' => 'Un autre texte.',
            ]);

        $reponse->assertStatus(409);
        $reponse->assertJsonPath('code', 'texte_type_cle_existante');
    }

    public function test_la_meme_cle_est_autorisee_dans_une_autre_filiale(): void
    {
        TexteType::factory()->create([
            'filiale_id' => $this->filialeB->getKey(),
            'cle' => 'conditions_paiement',
        ]);

        $reponse = $this->requeteAvec($this->dgFiliale)
            ->postJson('/api/v1/suivi/referentiels/textes-types', [
                'cle' => 'conditions_paiement',
                'contenu' => 'Texte de la filiale A.',
            ]);

        $reponse->assertStatus(201);
    }

    public function test_liste_triee_par_cle_et_cloisonnee_par_filiale(): void
    {
        TexteType::factory()->create(['filiale_id' => $this->filialeA->getKey(), 'cle' => 'zz_texte']);
        TexteType::factory()->create(['filiale_id' => $this->filialeA->getKey(), 'cle' => 'aa_texte']);
        TexteType::factory()->create(['filiale_id' => $this->filialeB->getKey(), 'cle' => 'mm_texte']);

        $reponse = $this->requeteAvec($this->dgFiliale)
            ->getJson('/api/v1/suivi/referentiels/textes-types');

        $reponse->assertOk();
        $cles = collect((array) $reponse->json('data'))->pluck('cle')->all();

        $this->assertSame(['aa_texte', 'zz_texte'], $cles);
    }

    public function test_modification_est_valide_pour_lauteur_de_sa_filiale(): void
    {
        $texte = TexteType::factory()->create([
            'filiale_id' => $this->filialeA->getKey(),
            'cle' => 'conditions_paiement',
            'contenu' => 'Ancien texte.',
        ]);

        $reponse = $this->requeteAvec($this->dgFiliale)
            ->patchJson('/api/v1/suivi/referentiels/textes-types/'.$texte->getKey(), [
                'contenu' => 'Nouveau texte.',
            ]);

        $reponse->assertOk();
        $reponse->assertJsonPath('contenu', 'Nouveau texte.');
    }

    public function test_modification_dun_texte_dune_autre_filiale_rend_404(): void
    {
        $texte = TexteType::factory()->create([
            'filiale_id' => $this->filialeB->getKey(),
            'cle' => 'conditions_paiement',
        ]);

        $reponse = $this->requeteAvec($this->dgFiliale)
            ->patchJson('/api/v1/suivi/referentiels/textes-types/'.$texte->getKey(), [
                'contenu' => 'Nouveau texte.',
            ]);

        $reponse->assertStatus(404);
    }

    public function test_suppression_physique_est_autorisee_et_efface_la_ligne(): void
    {
        $texte = TexteType::factory()->create([
            'filiale_id' => $this->filialeA->getKey(),
            'cle' => 'conditions_paiement',
        ]);

        $reponse = $this->requeteAvec($this->dgFiliale)
            ->deleteJson('/api/v1/suivi/referentiels/textes-types/'.$texte->getKey());

        $reponse->assertStatus(204);

        $this->assertNull(TexteType::withoutGlobalScopes()->find($texte->getKey()));
    }

    public function test_module_inactif_rend_404(): void
    {
        $autreGroupe = Groupe::factory()->create();
        $filialeSansModule = Filiale::factory()->for($autreGroupe)->create();
        $admin = Utilisateur::factory()->create(['filiale_id' => $filialeSansModule->getKey()]);
        $admin->assignRole('dg_filiale');

        $reponse = $this->requeteAvec($admin)
            ->getJson('/api/v1/suivi/referentiels/textes-types');

        $reponse->assertStatus(404);
    }
}
