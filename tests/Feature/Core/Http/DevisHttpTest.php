<?php

namespace Tests\Feature\Core\Http;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Modules\Core\Events\DevisAccepte;
use Modules\Core\Events\DevisEmis;
use Modules\Core\Models\Contact;
use Modules\Core\Models\Devis;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Groupe;
use Modules\Core\Models\Piste;
use Modules\Core\Models\Tiers;
use Modules\Core\Models\Utilisateur;
use Tests\Support\CreeLesRoles;
use Tests\TestCase;

/**
 * API-L2 tag Devis — GET/POST /devis, GET /devis/{id}, POST /devis/{id}/emettre,
 * POST /devis/{id}/reponse. RG-13, RG-16, RG-22, ADR-L2-05, CA-35.
 */
class DevisHttpTest extends TestCase
{
    use CreeLesRoles;
    use RefreshDatabase;

    private Filiale $filiale;

    private Utilisateur $commercial;

    private Piste $piste;

    protected function setUp(): void
    {
        parent::setUp();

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
            'statut' => 'en_cours',
        ]);
    }

    private function jeton(Utilisateur $utilisateur): string
    {
        return $utilisateur->createToken('api')->plainTextToken;
    }

    public function test_creation_dun_devis_en_mode_autonome_accepte_les_totaux(): void
    {
        $reponse = $this->withHeader('Authorization', 'Bearer '.$this->jeton($this->commercial))
            ->postJson('/api/v1/devis', [
                'piste_id' => $this->piste->getKey(),
                'total_ht' => 1000000,
                'total_tva' => 180000,
                'total_ttc' => 1180000,
            ]);

        $reponse->assertStatus(201);
        $reponse->assertJsonPath('statut', 'brouillon');
        $reponse->assertJsonPath('version', 1);
        $reponse->assertJsonPath('parent_id', null);
        $reponse->assertJsonPath('numero', null);
        $reponse->assertJsonPath('total_ht', 1000000);
    }

    public function test_numero_sans_externe_est_refuse(): void
    {
        $reponse = $this->withHeader('Authorization', 'Bearer '.$this->jeton($this->commercial))
            ->postJson('/api/v1/devis', [
                'piste_id' => $this->piste->getKey(),
                'numero' => 'DV-2026-001',
            ]);

        $reponse->assertStatus(422);
    }

    public function test_contact_destinataire_hors_tiers_est_refuse(): void
    {
        $autreTiers = Tiers::factory()->create(['filiale_id' => $this->filiale->getKey()]);
        $contactAilleurs = Contact::factory()->create(['filiale_id' => $this->filiale->getKey(), 'tiers_id' => $autreTiers->getKey()]);

        $reponse = $this->withHeader('Authorization', 'Bearer '.$this->jeton($this->commercial))
            ->postJson('/api/v1/devis', [
                'piste_id' => $this->piste->getKey(),
                'contact_destinataire_id' => $contactAilleurs->getKey(),
            ]);

        $reponse->assertStatus(422);
        $reponse->assertJsonPath('code', 'contact_hors_tiers');
    }

    /**
     * CA-35 — l'emission d'un devis passe la piste a offre_emise et publie
     * l'evenement DevisEmis avec sa charge utile complete.
     */
    public function test_ca35_emission_passe_la_piste_a_offre_emise_et_publie_levenement(): void
    {
        Event::fake([DevisEmis::class]);

        $devis = Devis::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'piste_id' => $this->piste->getKey(),
            'statut' => 'brouillon',
            'total_ht' => 500000,
        ]);

        $reponse = $this->withHeader('Authorization', 'Bearer '.$this->jeton($this->commercial))
            ->postJson('/api/v1/devis/'.$devis->getKey().'/emettre', ['mode_remise' => 'email']);

        $reponse->assertOk();
        $reponse->assertJsonPath('statut', 'emis');

        $this->assertSame('offre_emise', $this->piste->fresh()->statut);

        Event::assertDispatched(DevisEmis::class, function (DevisEmis $evenement) use ($devis): bool {
            return $evenement->devisId === $devis->getKey()
                && $evenement->pisteId === $this->piste->getKey()
                && $evenement->montantHt === 500000;
        });
    }

    public function test_emettre_un_devis_deja_emis_est_refuse(): void
    {
        $devis = Devis::factory()->emis()->create(['filiale_id' => $this->filiale->getKey(), 'piste_id' => $this->piste->getKey()]);

        $reponse = $this->withHeader('Authorization', 'Bearer '.$this->jeton($this->commercial))
            ->postJson('/api/v1/devis/'.$devis->getKey().'/emettre', ['mode_remise' => 'email']);

        $reponse->assertStatus(409);
        $reponse->assertJsonPath('code', 'transition_statut_interdite');
    }

    /**
     * RG-16 — l'acceptation d'un devis rend possible (mais ne force pas) le
     * passage de la piste a gagnee ; l'evenement DevisAccepte est publie.
     */
    public function test_reponse_acceptee_publie_levenement_et_permet_ensuite_de_gagner_la_piste(): void
    {
        Event::fake([DevisAccepte::class]);

        $devis = Devis::factory()->emis()->create(['filiale_id' => $this->filiale->getKey(), 'piste_id' => $this->piste->getKey()]);
        $this->piste->update(['statut' => 'negociation']);

        $reponse = $this->withHeader('Authorization', 'Bearer '.$this->jeton($this->commercial))
            ->postJson('/api/v1/devis/'.$devis->getKey().'/reponse', ['reponse' => 'accepte']);

        $reponse->assertOk();
        $reponse->assertJsonPath('statut', 'accepte');
        Event::assertDispatched(DevisAccepte::class);

        // La piste NE bascule PAS automatiquement : le gain reste explicite.
        $this->assertSame('negociation', $this->piste->fresh()->statut);

        $gagner = $this->withHeader('Authorization', 'Bearer '.$this->jeton($this->commercial))
            ->postJson('/api/v1/pistes/'.$this->piste->getKey().'/statut', ['statut' => 'gagnee']);

        $gagner->assertOk();
        $gagner->assertJsonPath('statut', 'gagnee');
    }

    /**
     * Le code metier reponse_devis_invalide reste atteignable (n'est pas
     * intercepte par une regle Laravel 'in:' generique dans la FormRequest).
     */
    public function test_reponse_hors_enum_rend_le_code_metier(): void
    {
        $devis = Devis::factory()->emis()->create(['filiale_id' => $this->filiale->getKey(), 'piste_id' => $this->piste->getKey()]);

        $reponse = $this->withHeader('Authorization', 'Bearer '.$this->jeton($this->commercial))
            ->postJson('/api/v1/devis/'.$devis->getKey().'/reponse', ['reponse' => 'valeur_invalide']);

        $reponse->assertStatus(422);
        $reponse->assertJsonPath('code', 'reponse_devis_invalide');
    }

    public function test_devis_en_tete_ne_rend_aucun_champ_de_suivi_ou_pilotage(): void
    {
        $devis = Devis::factory()->create(['filiale_id' => $this->filiale->getKey(), 'piste_id' => $this->piste->getKey()]);

        $reponse = $this->withHeader('Authorization', 'Bearer '.$this->jeton($this->commercial))
            ->getJson('/api/v1/devis/'.$devis->getKey());

        $reponse->assertOk();
        $corps = $reponse->json();
        $this->assertArrayNotHasKey('lignes', $corps);
        $this->assertArrayNotHasKey('probabilite', $corps);
        $this->assertArrayNotHasKey('evaluation', $corps);

        // ARB-L4-01 EXECUTE (L4d-1, ET-09/ADR-L4-07) : pdf_path ne sort plus
        // de l'API. pdf_url et pdf_url_expire_at le remplacent et valent
        // null tant qu'aucun PDF n'existe.
        $this->assertArrayNotHasKey('pdf_path', $corps);
        $this->assertNull($corps['pdf_url']);
        $this->assertNull($corps['pdf_url_expire_at']);
    }

    public function test_aucune_route_delete_sur_devis(): void
    {
        $devis = Devis::factory()->create(['filiale_id' => $this->filiale->getKey(), 'piste_id' => $this->piste->getKey()]);

        $reponse = $this->withHeader('Authorization', 'Bearer '.$this->jeton($this->commercial))
            ->deleteJson('/api/v1/devis/'.$devis->getKey());

        $this->assertContains($reponse->status(), [404, 405]);
    }
}
