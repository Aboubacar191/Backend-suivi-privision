<?php

namespace Tests\Feature\Core\Http;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Core\Models\Contact;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Groupe;
use Modules\Core\Models\Tiers;
use Modules\Core\Models\Utilisateur;
use Tests\Support\CreeLesRoles;
use Tests\TestCase;

/**
 * API-L2 tag Contacts — GET/POST /tiers/{id}/contacts, PATCH /contacts/{id}.
 */
class ContactsHttpTest extends TestCase
{
    use CreeLesRoles;
    use RefreshDatabase;

    private Filiale $filiale;

    private Utilisateur $commercial;

    private Tiers $tiers;

    protected function setUp(): void
    {
        parent::setUp();

        $this->creeLesRoles();

        $groupe = Groupe::factory()->create();
        $this->filiale = Filiale::factory()->for($groupe)->create();
        $this->commercial = Utilisateur::factory()->create(['filiale_id' => $this->filiale->getKey()]);
        $this->commercial->assignRole('commercial');
        $this->tiers = Tiers::factory()->create(['filiale_id' => $this->filiale->getKey(), 'titulaire_id' => $this->commercial->getKey()]);
    }

    private function jeton(Utilisateur $utilisateur): string
    {
        return $utilisateur->createToken('api')->plainTextToken;
    }

    public function test_creation_dun_contact_deduit_le_tiers_et_la_filiale_du_chemin(): void
    {
        $reponse = $this->withHeader('Authorization', 'Bearer '.$this->jeton($this->commercial))
            ->postJson('/api/v1/tiers/'.$this->tiers->getKey().'/contacts', [
                'nom' => 'Kone',
                'prenom' => 'Awa',
            ]);

        $reponse->assertStatus(201);
        $reponse->assertJsonPath('tiers_id', $this->tiers->getKey());
        $reponse->assertJsonPath('filiale_id', $this->filiale->getKey());
        $reponse->assertJsonPath('actif', true);
    }

    /**
     * API-L2 EcritureContact : « tiers_id n'est pas accepte dans le corps »
     * — impossible de rattacher un contact a un tiers d'une autre filiale.
     */
    public function test_tiers_id_soumis_dans_le_corps_est_refuse(): void
    {
        $reponse = $this->withHeader('Authorization', 'Bearer '.$this->jeton($this->commercial))
            ->postJson('/api/v1/tiers/'.$this->tiers->getKey().'/contacts', [
                'nom' => 'Kone',
                'tiers_id' => 999999,
            ]);

        $reponse->assertStatus(422);
    }

    public function test_liste_des_contacts_filtre_par_defaut_sur_les_actifs(): void
    {
        Contact::factory()->create(['filiale_id' => $this->filiale->getKey(), 'tiers_id' => $this->tiers->getKey(), 'actif' => true]);
        Contact::factory()->create(['filiale_id' => $this->filiale->getKey(), 'tiers_id' => $this->tiers->getKey(), 'actif' => false]);

        $reponse = $this->withHeader('Authorization', 'Bearer '.$this->jeton($this->commercial))
            ->getJson('/api/v1/tiers/'.$this->tiers->getKey().'/contacts');

        $reponse->assertOk();
        $this->assertCount(1, $reponse->json('data'));

        $avecInactifs = $this->withHeader('Authorization', 'Bearer '.$this->jeton($this->commercial))
            ->getJson('/api/v1/tiers/'.$this->tiers->getKey().'/contacts?actif=false');

        $avecInactifs->assertOk();
        $this->assertCount(1, $avecInactifs->json('data'));
    }

    /**
     * RG-25 — desactiver le contact de facturation d'un tiers est refuse
     * (409) : le dossier de facturation deviendrait inexploitable.
     */
    public function test_desactiver_le_contact_de_facturation_dun_tiers_est_refuse(): void
    {
        $contact = Contact::factory()->create(['filiale_id' => $this->filiale->getKey(), 'tiers_id' => $this->tiers->getKey()]);
        $this->tiers->update(['contact_facturation_id' => $contact->getKey()]);

        $reponse = $this->withHeader('Authorization', 'Bearer '.$this->jeton($this->commercial))
            ->patchJson('/api/v1/contacts/'.$contact->getKey(), ['actif' => false]);

        $reponse->assertStatus(409);
        $reponse->assertJsonPath('code', 'transition_statut_interdite');
        $this->assertTrue($contact->fresh()->actif);
    }

    public function test_tiers_id_nest_pas_modifiable_par_patch(): void
    {
        $contact = Contact::factory()->create(['filiale_id' => $this->filiale->getKey(), 'tiers_id' => $this->tiers->getKey()]);

        $reponse = $this->withHeader('Authorization', 'Bearer '.$this->jeton($this->commercial))
            ->patchJson('/api/v1/contacts/'.$contact->getKey(), ['tiers_id' => 999999]);

        $reponse->assertStatus(422);
    }

    public function test_aucune_route_delete_sur_contacts(): void
    {
        $contact = Contact::factory()->create(['filiale_id' => $this->filiale->getKey(), 'tiers_id' => $this->tiers->getKey()]);

        $reponse = $this->withHeader('Authorization', 'Bearer '.$this->jeton($this->commercial))
            ->deleteJson('/api/v1/contacts/'.$contact->getKey());

        $this->assertContains($reponse->status(), [404, 405]);
    }
}
