<?php

namespace Tests\Feature\Core\Http;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Core\Models\Activite;
use Modules\Core\Models\Contact;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Groupe;
use Modules\Core\Models\Piste;
use Modules\Core\Models\Tiers;
use Modules\Core\Models\TypeActivite;
use Modules\Core\Models\Utilisateur;
use Tests\Support\CreeLesRoles;
use Tests\TestCase;

/**
 * API-L2 tag Activites — GET/POST /activites, PATCH /activites/{id},
 * POST /activites/{id}/correctif. RG-10, RG-22, CA-34, CA-40.
 */
class ActivitesHttpTest extends TestCase
{
    use CreeLesRoles;
    use RefreshDatabase;

    private Filiale $filiale;

    private Utilisateur $commercial;

    private Tiers $tiers;

    private TypeActivite $typeActivite;

    protected function setUp(): void
    {
        parent::setUp();

        $this->creeLesRoles();

        $groupe = Groupe::factory()->create();
        $this->filiale = Filiale::factory()->for($groupe)->create();
        $this->commercial = Utilisateur::factory()->create(['filiale_id' => $this->filiale->getKey()]);
        $this->commercial->assignRole('commercial');
        $this->tiers = Tiers::factory()->create(['filiale_id' => $this->filiale->getKey()]);
        $this->typeActivite = TypeActivite::factory()->create(['filiale_id' => $this->filiale->getKey()]);
    }

    private function jeton(Utilisateur $utilisateur): string
    {
        return $utilisateur->createToken('api')->plainTextToken;
    }

    /**
     * CA-34 — une activite datee dans le futur est refusee (422).
     */
    public function test_ca34_une_activite_datee_dans_le_futur_est_refusee(): void
    {
        $reponse = $this->withHeader('Authorization', 'Bearer '.$this->jeton($this->commercial))
            ->postJson('/api/v1/activites', [
                'tiers_id' => $this->tiers->getKey(),
                'type_activite_id' => $this->typeActivite->getKey(),
                'date_heure' => now()->addDay()->toIso8601String(),
                'objet' => 'Appel de suivi',
            ]);

        $reponse->assertStatus(422);
        $reponse->assertJsonPath('code', 'date_activite_future');
    }

    public function test_creation_dune_activite_sans_piste_ni_tiers_est_refusee(): void
    {
        $reponse = $this->withHeader('Authorization', 'Bearer '.$this->jeton($this->commercial))
            ->postJson('/api/v1/activites', [
                'date_heure' => now()->subHour()->toIso8601String(),
                'objet' => 'Appel de suivi',
            ]);

        $reponse->assertStatus(422);
    }

    public function test_creation_dune_activite_rattachee_a_une_piste_deduit_le_tiers(): void
    {
        $piste = Piste::factory()->create(['filiale_id' => $this->filiale->getKey(), 'tiers_id' => $this->tiers->getKey(), 'porteur_id' => $this->commercial->getKey()]);

        $reponse = $this->withHeader('Authorization', 'Bearer '.$this->jeton($this->commercial))
            ->postJson('/api/v1/activites', [
                'piste_id' => $piste->getKey(),
                'type_activite_id' => $this->typeActivite->getKey(),
                'date_heure' => now()->subHour()->toIso8601String(),
                'objet' => 'Visite terrain',
            ]);

        $reponse->assertStatus(201);
        $reponse->assertJsonPath('piste_id', $piste->getKey());
        $reponse->assertJsonPath('tiers_id', $this->tiers->getKey());
    }

    public function test_participant_avec_zero_ou_deux_identites_est_refuse(): void
    {
        $reponse = $this->withHeader('Authorization', 'Bearer '.$this->jeton($this->commercial))
            ->postJson('/api/v1/activites', [
                'tiers_id' => $this->tiers->getKey(),
                'type_activite_id' => $this->typeActivite->getKey(),
                'date_heure' => now()->subHour()->toIso8601String(),
                'objet' => 'Reunion',
                'participants' => [['contact_id' => null, 'utilisateur_id' => null]],
            ]);

        $reponse->assertStatus(422);
    }

    public function test_participants_valides_sont_persistes(): void
    {
        $contact = Contact::factory()->create(['filiale_id' => $this->filiale->getKey(), 'tiers_id' => $this->tiers->getKey()]);

        $reponse = $this->withHeader('Authorization', 'Bearer '.$this->jeton($this->commercial))
            ->postJson('/api/v1/activites', [
                'tiers_id' => $this->tiers->getKey(),
                'type_activite_id' => $this->typeActivite->getKey(),
                'date_heure' => now()->subHour()->toIso8601String(),
                'objet' => 'Reunion',
                'participants' => [
                    ['contact_id' => $contact->getKey()],
                    ['utilisateur_id' => $this->commercial->getKey()],
                ],
            ]);

        $reponse->assertStatus(201);
        $this->assertCount(2, $reponse->json('participants'));
        $this->assertDatabaseHas('core.participant_activite', ['contact_id' => $contact->getKey()]);
        $this->assertDatabaseHas('core.participant_activite', ['utilisateur_id' => $this->commercial->getKey()]);
    }

    /**
     * CA-34 — hors delai, la modification directe est refusee (403) au
     * profit d'un correctif trace (201).
     */
    public function test_ca34_hors_delai_le_patch_direct_est_refuse_le_correctif_reste_ouvert(): void
    {
        $activite = Activite::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'tiers_id' => $this->tiers->getKey(),
            'auteur_id' => $this->commercial->getKey(),
            'objet' => 'Premier contact',
            'date_heure' => now()->subDays(3),
            'created_at' => now()->subHours(72),
        ]);

        $patch = $this->withHeader('Authorization', 'Bearer '.$this->jeton($this->commercial))
            ->patchJson('/api/v1/activites/'.$activite->getKey(), ['objet' => 'Correction directe']);

        $patch->assertStatus(403);
        $patch->assertJsonPath('code', 'activite_hors_delai_modification');

        $correctif = $this->withHeader('Authorization', 'Bearer '.$this->jeton($this->commercial))
            ->postJson('/api/v1/activites/'.$activite->getKey().'/correctif', [
                'date_heure' => now()->subHour()->toIso8601String(),
                'objet' => 'Objet corrige',
            ]);

        $correctif->assertStatus(201);
        $correctif->assertJsonPath('correctif_de_id', $activite->getKey());

        // L'originale n'est NI modifiee NI masquee (RG-10, RG-22).
        $this->assertSame('Premier contact', $activite->fresh()->objet);
    }

    /**
     * RG-10 — dans le delai, la modification directe reussit.
     */
    public function test_dans_le_delai_le_patch_direct_reussit(): void
    {
        $activite = Activite::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'tiers_id' => $this->tiers->getKey(),
            'auteur_id' => $this->commercial->getKey(),
            'objet' => 'Premier contact',
            'date_heure' => now()->subHour(),
        ]);

        $patch = $this->withHeader('Authorization', 'Bearer '.$this->jeton($this->commercial))
            ->patchJson('/api/v1/activites/'.$activite->getKey(), ['objet' => 'Objet mis a jour']);

        $patch->assertOk();
        $patch->assertJsonPath('objet', 'Objet mis a jour');
    }

    public function test_aucune_route_delete_sur_activites(): void
    {
        $activite = Activite::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'tiers_id' => $this->tiers->getKey(),
            'auteur_id' => $this->commercial->getKey(),
        ]);

        $reponse = $this->withHeader('Authorization', 'Bearer '.$this->jeton($this->commercial))
            ->deleteJson('/api/v1/activites/'.$activite->getKey());

        $this->assertContains($reponse->status(), [404, 405]);
    }

    public function test_filtre_du_au_incoherent_est_refuse(): void
    {
        $reponse = $this->withHeader('Authorization', 'Bearer '.$this->jeton($this->commercial))
            ->getJson('/api/v1/activites?du=2026-06-10&au=2026-06-01');

        $reponse->assertStatus(422);
    }
}
