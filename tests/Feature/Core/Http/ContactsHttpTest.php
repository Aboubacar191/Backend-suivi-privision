<?php

namespace Tests\Feature\Core\Http;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Core\Models\Contact;
use Modules\Core\Models\Equipe;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\FonctionDecisionnelle;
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

    /**
     * @param  array<int, array<string, mixed>>  $lignes
     * @return array<string, mixed>
     */
    private function ligneDuContact(array $lignes, int $contactId): array
    {
        foreach ($lignes as $ligne) {
            if ($ligne['id'] === $contactId) {
                return $ligne;
            }
        }

        $this->fail("Aucune ligne pour le contact #{$contactId} dans la reponse.");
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
     * Demande directe du 2026-10-09 (hors maquette) : Contact.fonction_decisionnelle
     * porte desormais `code`, SANS passer par ReferentielResumeResource (qui ne
     * l'expose jamais — voir ReferentielsHttpTest pour l'etancheite croisee des
     * quatre autres referentiels).
     */
    public function test_fonction_decisionnelle_dun_contact_porte_son_code(): void
    {
        $fonction = FonctionDecisionnelle::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'libelle' => 'Directeur des systemes d\'information',
            'code' => 'DSI',
        ]);
        $contact = Contact::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'tiers_id' => $this->tiers->getKey(),
            'fonction_decisionnelle_id' => $fonction->getKey(),
        ]);

        $reponse = $this->withHeader('Authorization', 'Bearer '.$this->jeton($this->commercial))
            ->getJson('/api/v1/tiers/'.$this->tiers->getKey().'/contacts');

        $reponse->assertOk();
        $ligne = $this->ligneDuContact($reponse->json('data'), $contact->getKey());
        $this->assertSame('DSI', $ligne['fonction_decisionnelle']['code']);
        $this->assertSame($fonction->libelle, $ligne['fonction_decisionnelle']['libelle']);
    }

    /**
     * Un contact dont la fonction decisionnelle n'a pas encore de code saisi
     * (ecran 91) rend `code: null` — jamais une chaine vide ni un champ absent.
     */
    public function test_fonction_decisionnelle_sans_code_rend_null(): void
    {
        $fonction = FonctionDecisionnelle::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'code' => null,
        ]);
        $contact = Contact::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'tiers_id' => $this->tiers->getKey(),
            'fonction_decisionnelle_id' => $fonction->getKey(),
        ]);

        $reponse = $this->withHeader('Authorization', 'Bearer '.$this->jeton($this->commercial))
            ->getJson('/api/v1/tiers/'.$this->tiers->getKey().'/contacts');

        $ligne = $this->ligneDuContact($reponse->json('data'), $contact->getKey());
        $this->assertNull($ligne['fonction_decisionnelle']['code']);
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

    /**
     * Audit du 2026-12-03 — GET /contacts (indexGlobal) n'appelait aucun
     * authorize() : corrigé pour passer par ContactPolicy::viewAny().
     */
    public function test_liste_globale_des_contacts_exige_une_authentification(): void
    {
        $reponse = $this->getJson('/api/v1/contacts');

        $reponse->assertStatus(401);
    }

    /**
     * Audit du 2026-12-03 (bascule Mode Commercial/Manager, ecran Contacts)
     * — `titulaire_id` est le VRAI filtre "mes contacts" (un contact n'a
     * pas de titulaire propre, il herite de celui de son tiers). Avant
     * cette correction, `ContactService.listerTous()` recevait un
     * parametre jamais transmis (`_portefeuille`) : le Mode Commercial
     * n'avait aucun effet sur cette liste.
     */
    public function test_filtre_titulaire_id_restreint_aux_contacts_des_tiers_du_titulaire(): void
    {
        $autreCommercial = Utilisateur::factory()->create(['filiale_id' => $this->filiale->getKey()]);
        $autreCommercial->assignRole('commercial');
        $tiersAutre = Tiers::factory()->create(['filiale_id' => $this->filiale->getKey(), 'titulaire_id' => $autreCommercial->getKey()]);

        $contactDuCommercial = Contact::factory()->create(['filiale_id' => $this->filiale->getKey(), 'tiers_id' => $this->tiers->getKey()]);
        $contactDeLautre = Contact::factory()->create(['filiale_id' => $this->filiale->getKey(), 'tiers_id' => $tiersAutre->getKey()]);

        $reponse = $this->withHeader('Authorization', 'Bearer '.$this->jeton($this->commercial))
            ->getJson('/api/v1/contacts?titulaire_id='.$this->commercial->getKey());

        $reponse->assertOk();
        $ids = array_column($reponse->json('data'), 'id');

        $this->assertContains($contactDuCommercial->getKey(), $ids);
        $this->assertNotContains($contactDeLautre->getKey(), $ids);
    }

    /**
     * Audit du 2026-12-03 — meme correction que TiersController::index() :
     * ContactPolicy::view() restreint responsable_commercial a
     * Contact::releveDeLequipe() (titulaire du tiers dans SA SEULE
     * equipe), jamais applique a GET /contacts auparavant.
     */
    public function test_un_responsable_commercial_ne_voit_que_les_contacts_de_son_equipe(): void
    {
        $equipeA = Equipe::factory()->for($this->filiale, 'filiale')->create();
        $equipeB = Equipe::factory()->for($this->filiale, 'filiale')->create();

        $responsable = Utilisateur::factory()->create(['filiale_id' => $this->filiale->getKey(), 'equipe_id' => $equipeA->getKey()]);
        $responsable->assignRole('responsable_commercial');

        $membreEquipeA = Utilisateur::factory()->create(['filiale_id' => $this->filiale->getKey(), 'equipe_id' => $equipeA->getKey()]);
        $membreEquipeB = Utilisateur::factory()->create(['filiale_id' => $this->filiale->getKey(), 'equipe_id' => $equipeB->getKey()]);

        $tiersEquipeA = Tiers::factory()->create(['filiale_id' => $this->filiale->getKey(), 'titulaire_id' => $membreEquipeA->getKey()]);
        $tiersEquipeB = Tiers::factory()->create(['filiale_id' => $this->filiale->getKey(), 'titulaire_id' => $membreEquipeB->getKey()]);

        $contactEquipeA = Contact::factory()->create(['filiale_id' => $this->filiale->getKey(), 'tiers_id' => $tiersEquipeA->getKey()]);
        $contactEquipeB = Contact::factory()->create(['filiale_id' => $this->filiale->getKey(), 'tiers_id' => $tiersEquipeB->getKey()]);

        $reponse = $this->withHeader('Authorization', 'Bearer '.$this->jeton($responsable))
            ->getJson('/api/v1/contacts');

        $reponse->assertOk();
        $ids = array_column($reponse->json('data'), 'id');

        $this->assertContains($contactEquipeA->getKey(), $ids);
        $this->assertNotContains($contactEquipeB->getKey(), $ids);
    }
}
