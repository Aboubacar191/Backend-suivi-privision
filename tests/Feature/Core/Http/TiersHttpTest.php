<?php

namespace Tests\Feature\Core\Http;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Modules\Core\Models\Contact;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Groupe;
use Modules\Core\Models\Tiers;
use Modules\Core\Models\Utilisateur;
use Tests\Support\CreeLesRoles;
use Tests\TestCase;

/**
 * API-L2 tag Tiers — GET/POST /tiers, GET/PATCH /tiers/{id},
 * POST /tiers/{id}/archiver, POST /tiers/{id}/convertir,
 * POST /tiers/{id}/conversion/valider. CA-31, CA-32, CA-36, CA-37.
 */
class TiersHttpTest extends TestCase
{
    use CreeLesRoles;
    use RefreshDatabase;

    private Filiale $filiale;

    private Utilisateur $commercial;

    protected function setUp(): void
    {
        parent::setUp();

        $this->creeLesRoles();

        $groupe = Groupe::factory()->create();
        $this->filiale = Filiale::factory()->for($groupe)->create();
        $this->commercial = Utilisateur::factory()->create(['filiale_id' => $this->filiale->getKey()]);
        $this->commercial->assignRole('commercial');
    }

    private function jeton(Utilisateur $utilisateur): string
    {
        return $utilisateur->createToken('api')->plainTextToken;
    }

    /**
     * CA-31 — nom strictement identique : 409 doublon_nom_identique, PAS
     * confirmable, le corps porte le doublon trouve.
     */
    public function test_ca31_doublon_nom_identique_refuse_meme_avec_confirmation(): void
    {
        Tiers::factory()->create(['filiale_id' => $this->filiale->getKey(), 'raison_sociale' => 'Societe Alpha']);

        $reponse = $this->withHeader('Authorization', 'Bearer '.$this->jeton($this->commercial))
            ->postJson('/api/v1/tiers', ['raison_sociale' => 'Societe Alpha']);

        $reponse->assertStatus(409);
        $reponse->assertJsonPath('code', 'doublon_nom_identique');
        $reponse->assertJsonPath('confirmable', false);
        $reponse->assertJsonPath('doublons.0.critere', 'nom');
        $reponse->assertJsonPath('doublons.0.tiers.raison_sociale', 'Societe Alpha');

        // confirmer_doublon=true NE DESACTIVE JAMAIS le controle du nom.
        $rejoue = $this->withHeader('Authorization', 'Bearer '.$this->jeton($this->commercial))
            ->postJson('/api/v1/tiers', ['raison_sociale' => 'Societe Alpha', 'confirmer_doublon' => true]);

        $rejoue->assertStatus(409);
        $rejoue->assertJsonPath('code', 'doublon_nom_identique');
    }

    /**
     * CA-31 — meme RCCM, nom different : 409 doublon_rccm_probable,
     * CONFIRMABLE, rejouable avec confirmer_doublon=true.
     */
    public function test_ca31_doublon_rccm_probable_est_confirmable(): void
    {
        Tiers::factory()->create(['filiale_id' => $this->filiale->getKey(), 'raison_sociale' => 'Beta SARL', 'rccm' => 'CI-ABJ-2024-B-001']);

        $reponse = $this->withHeader('Authorization', 'Bearer '.$this->jeton($this->commercial))
            ->postJson('/api/v1/tiers', ['raison_sociale' => 'Gamma SA', 'rccm' => 'CI-ABJ-2024-B-001']);

        $reponse->assertStatus(409);
        $reponse->assertJsonPath('code', 'doublon_rccm_probable');
        $reponse->assertJsonPath('confirmable', true);
        $reponse->assertJsonPath('doublons.0.critere', 'rccm');

        $confirme = $this->withHeader('Authorization', 'Bearer '.$this->jeton($this->commercial))
            ->postJson('/api/v1/tiers', ['raison_sociale' => 'Gamma SA', 'rccm' => 'CI-ABJ-2024-B-001', 'confirmer_doublon' => true]);

        $confirme->assertStatus(201);
        $confirme->assertJsonPath('raison_sociale', 'Gamma SA');
        $confirme->assertJsonPath('statut', 'prospect');
    }

    /**
     * CA-32 — un homonyme d'une AUTRE filiale n'est jamais signale.
     */
    public function test_ca32_homonyme_dune_autre_filiale_nest_pas_signale(): void
    {
        $groupe = Groupe::factory()->create();
        $filialeB = Filiale::factory()->for($groupe)->create();
        Tiers::factory()->create(['filiale_id' => $filialeB->getKey(), 'raison_sociale' => 'Delta Industries']);

        $reponse = $this->withHeader('Authorization', 'Bearer '.$this->jeton($this->commercial))
            ->postJson('/api/v1/tiers', ['raison_sociale' => 'Delta Industries']);

        $reponse->assertStatus(201);
    }

    /**
     * CA-37 — la conversion est irreversible : le champ statut est REFUSE
     * (422) sur PATCH, quelle que soit la valeur visee, y compris
     * client -> prospect. Aucun chemin de ce contrat n'accepte 'statut'.
     */
    public function test_ca37_statut_nest_jamais_modifiable_par_patch(): void
    {
        $client = Tiers::factory()->client()->create(['filiale_id' => $this->filiale->getKey(), 'titulaire_id' => $this->commercial->getKey()]);

        $reponse = $this->withHeader('Authorization', 'Bearer '.$this->jeton($this->commercial))
            ->patchJson('/api/v1/tiers/'.$client->getKey(), ['statut' => 'prospect']);

        $reponse->assertStatus(422);
        $this->assertSame('client', $client->fresh()->statut);
    }

    public function test_modification_dun_champ_ordinaire_reussit(): void
    {
        $tiers = Tiers::factory()->create(['filiale_id' => $this->filiale->getKey(), 'titulaire_id' => $this->commercial->getKey()]);

        $reponse = $this->withHeader('Authorization', 'Bearer '.$this->jeton($this->commercial))
            ->patchJson('/api/v1/tiers/'.$tiers->getKey(), ['ville' => 'Bouake']);

        $reponse->assertOk();
        $reponse->assertJsonPath('ville', 'Bouake');
    }

    /**
     * API-L2 operationId=modifierTiers : « une modification de
     * raison_sociale rejoue la detection de doublon du LEG NOM » —
     * renommer une fiche pour en faire un homonyme d'une autre est le meme
     * defaut que RG-21 a la creation, par un autre chemin.
     */
    public function test_renommer_un_tiers_en_homonyme_actif_est_refuse(): void
    {
        Tiers::factory()->create(['filiale_id' => $this->filiale->getKey(), 'raison_sociale' => 'Cible Existante']);
        $tiers = Tiers::factory()->create(['filiale_id' => $this->filiale->getKey(), 'raison_sociale' => 'Nom Original', 'titulaire_id' => $this->commercial->getKey()]);

        $reponse = $this->withHeader('Authorization', 'Bearer '.$this->jeton($this->commercial))
            ->patchJson('/api/v1/tiers/'.$tiers->getKey(), ['raison_sociale' => 'Cible Existante']);

        $reponse->assertStatus(409);
        $reponse->assertJsonPath('code', 'doublon_nom_identique');
        $reponse->assertJsonPath('doublons.0.critere', 'nom');
        $this->assertSame('Nom Original', $tiers->fresh()->raison_sociale);
    }

    /**
     * CA-36 — informations de facturation incompletes des la demande :
     * impossible avec le contrat (les cinq champs sont required), donc la
     * preuve porte sur l'AUTRE moitie du critere : la conversion reste EN
     * ATTENTE tant qu'elle n'est pas validee (validation_conversion_active
     * vaut true par defaut, Modules\Core\Services\Repli\ParametresFilialeParDefaut),
     * aucun code_client n'est attribue, le tiers reste prospect.
     */
    public function test_ca36_conversion_reste_en_attente_tant_quelle_nest_pas_validee(): void
    {
        $tiers = Tiers::factory()->create(['filiale_id' => $this->filiale->getKey(), 'titulaire_id' => $this->commercial->getKey()]);
        $contact = Contact::factory()->create(['filiale_id' => $this->filiale->getKey(), 'tiers_id' => $tiers->getKey()]);

        $reponse = $this->withHeader('Authorization', 'Bearer '.$this->jeton($this->commercial))
            ->postJson('/api/v1/tiers/'.$tiers->getKey().'/convertir', [
                'rccm' => 'CI-ABJ-2024-X-001',
                'compte_contribuable' => 'CC-001',
                'adresse_facturation' => 'Abidjan, Plateau',
                'contact_facturation_id' => $contact->getKey(),
                'conditions_paiement' => '30 jours',
            ]);

        $reponse->assertOk();
        $reponse->assertJsonPath('conversion_en_attente', true);
        $reponse->assertJsonPath('tiers.statut', 'prospect');
        $reponse->assertJsonPath('tiers.code_client', null);

        $this->assertDatabaseHas('core.historique_statut_tiers', [
            'tiers_id' => $tiers->getKey(),
            'nouveau_statut' => 'client',
            'valide_par' => null,
        ]);

        // Validation par un dg_filiale : la conversion aboutit. Changement
        // d'acteur AUTHENTIFIE au sein du MEME test -> Auth::forgetGuards()
        // est OBLIGATOIRE (Illuminate\Auth\RequestGuard memoise le premier
        // utilisateur resolu pour la duree de vie du garde ; sans cela le
        // second appel HTTP serait encore vu comme $this->commercial, meme
        // convention deja etablie par tests/Feature/Core/Http/PerimetreHttpTest.php
        // et tests/Feature/Core/Http/OrganisationHttpTest.php).
        Auth::forgetGuards();

        $dg = Utilisateur::factory()->create(['filiale_id' => $this->filiale->getKey()]);
        $dg->assignRole('dg_filiale');

        $validation = $this->withHeader('Authorization', 'Bearer '.$this->jeton($dg))
            ->postJson('/api/v1/tiers/'.$tiers->getKey().'/conversion/valider');

        $validation->assertOk();
        $validation->assertJsonPath('conversion_en_attente', false);
        $validation->assertJsonPath('tiers.statut', 'client');
        $this->assertNotNull($tiers->fresh()->converti_at);
    }

    public function test_pagination_par_page_est_plafonnee_a_cent(): void
    {
        Tiers::factory()->count(120)->create(['filiale_id' => $this->filiale->getKey()]);

        $reponse = $this->withHeader('Authorization', 'Bearer '.$this->jeton($this->commercial))
            ->getJson('/api/v1/tiers?par_page=1000');

        $reponse->assertOk();
        $reponse->assertJsonPath('meta.par_page', 100);
        $this->assertCount(100, $reponse->json('data'));
    }

    public function test_archivage_retire_le_tiers_de_la_liste_par_defaut(): void
    {
        $tiers = Tiers::factory()->create(['filiale_id' => $this->filiale->getKey(), 'titulaire_id' => $this->commercial->getKey()]);

        $archivage = $this->withHeader('Authorization', 'Bearer '.$this->jeton($this->commercial))
            ->postJson('/api/v1/tiers/'.$tiers->getKey().'/archiver', ['motif' => 'Doublon confirme apres verification manuelle']);

        $archivage->assertStatus(204);
        $archivage->assertNoContent();

        $liste = $this->withHeader('Authorization', 'Bearer '.$this->jeton($this->commercial))->getJson('/api/v1/tiers');
        $liste->assertOk();
        $this->assertSame([], array_filter($liste->json('data'), fn (array $ligne): bool => $ligne['id'] === $tiers->getKey()));

        $listeArchives = $this->withHeader('Authorization', 'Bearer '.$this->jeton($this->commercial))->getJson('/api/v1/tiers?statut=archive');
        $listeArchives->assertOk();
        $this->assertNotEmpty(array_filter($listeArchives->json('data'), fn (array $ligne): bool => $ligne['id'] === $tiers->getKey()));
    }

    /**
     * RG-22, CA-40 — aucune route DELETE n'existe sur /tiers/{id} : le
     * framework refuse (404 route absente ou 405 methode non autorisee
     * selon la resolution du routeur), jamais un succes.
     */
    public function test_aucune_route_delete_sur_tiers(): void
    {
        $tiers = Tiers::factory()->create(['filiale_id' => $this->filiale->getKey()]);

        $reponse = $this->withHeader('Authorization', 'Bearer '.$this->jeton($this->commercial))
            ->deleteJson('/api/v1/tiers/'.$tiers->getKey());

        $this->assertContains($reponse->status(), [404, 405]);
        $this->assertNotNull(Tiers::query()->find($tiers->getKey()), 'Aucune suppression physique.');
    }
}
