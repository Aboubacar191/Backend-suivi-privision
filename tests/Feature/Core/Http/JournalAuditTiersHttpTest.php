<?php

namespace Tests\Feature\Core\Http;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Groupe;
use Modules\Core\Models\JournalAudit as JournalAuditModele;
use Modules\Core\Models\Tiers;
use Modules\Core\Models\Utilisateur;
use Tests\Support\CreeLesRoles;
use Tests\TestCase;

/**
 * API-L2 operationId=listerJournalAuditTiers — GET /tiers/{id}/journal-audit
 * (onglet « Historique » de la fiche tiers, ecran 26, AJOUTE le 08/10/2026).
 *
 * Route INDEPENDANTE de GET /journal-audit (reservee aux admins par
 * JournalAuditPolicy::viewAny, NON REOUVERTE ICI) : l'autorisation vient de
 * TiersPolicy::view sur le tiers du chemin, le filtrage protecteur vient du
 * WHERE objet_type='tiers' AND objet_id={id} cote serveur
 * (JournalAuditController::pourTiers).
 */
class JournalAuditTiersHttpTest extends TestCase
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

        $this->tiers = Tiers::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'titulaire_id' => $this->commercial->getKey(),
        ]);
    }

    private function jeton(Utilisateur $utilisateur): string
    {
        return $utilisateur->createToken('api')->plainTextToken;
    }

    /**
     * Un commercial titulaire du tiers (donc autorise par TiersPolicy::view,
     * meme regime que GET /tiers/{id}) voit l'historique de CE tiers.
     */
    public function test_commercial_voit_lhistorique_dun_tiers_quil_a_le_droit_de_consulter(): void
    {
        JournalAuditModele::query()->create([
            'utilisateur_id' => $this->commercial->getKey(),
            'action' => 'modification_tiers',
            'objet_type' => 'tiers',
            'objet_id' => $this->tiers->getKey(),
            'avant' => ['effectif' => 1380],
            'apres' => ['effectif' => 1450],
            'ip' => '198.51.100.10',
            'date' => now(),
        ]);

        $reponse = $this->withHeader('Authorization', 'Bearer '.$this->jeton($this->commercial))
            ->getJson('/api/v1/tiers/'.$this->tiers->getKey().'/journal-audit');

        $reponse->assertOk();
        $reponse->assertJsonPath('data.0.action', 'modification_tiers');
        $reponse->assertJsonPath('data.0.objet_type', 'tiers');
        $reponse->assertJsonPath('data.0.objet_id', $this->tiers->getKey());
        $reponse->assertJsonPath('data.0.avant.effectif', 1380);
        $reponse->assertJsonPath('data.0.apres.effectif', 1450);
        $reponse->assertJsonPath('data.0.utilisateur.id', $this->commercial->getKey());
        $reponse->assertJsonCount(1, 'data');
    }

    /**
     * Un tiers d'une AUTRE filiale est hors du Global Scope de
     * Modules\Core\Models\Tiers (AppartientAFiliale) : findOrFail() echoue
     * AVANT meme d'atteindre TiersPolicy::view -> 404, meme convention que
     * GET /tiers/{id} (TiersController::show) et GET /tiers/{id}/contacts
     * (ContactController::index). Jamais un 200 a page vide : le tiers
     * n'existe simplement pas pour cet appelant.
     */
    public function test_tiers_dune_autre_filiale_rend_404(): void
    {
        $groupe = Groupe::factory()->create();
        $filialeB = Filiale::factory()->for($groupe)->create();
        $titulaireB = Utilisateur::factory()->create(['filiale_id' => $filialeB->getKey()]);
        $tiersB = Tiers::factory()->create([
            'filiale_id' => $filialeB->getKey(),
            'titulaire_id' => $titulaireB->getKey(),
        ]);

        JournalAuditModele::query()->create([
            'utilisateur_id' => $titulaireB->getKey(),
            'action' => 'modification_tiers',
            'objet_type' => 'tiers',
            'objet_id' => $tiersB->getKey(),
            'avant' => ['effectif' => 10],
            'apres' => ['effectif' => 20],
            'ip' => '198.51.100.20',
            'date' => now(),
        ]);

        $reponse = $this->withHeader('Authorization', 'Bearer '.$this->jeton($this->commercial))
            ->getJson('/api/v1/tiers/'.$tiersB->getKey().'/journal-audit');

        $reponse->assertStatus(404);
    }

    /**
     * Filtrage SERVEUR strict : une ligne d'un AUTRE objet (ici un contact,
     * objet_type='contact') ou d'un AUTRE tiers (meme objet_type='tiers',
     * objet_id different) n'apparait JAMAIS dans la reponse, meme si
     * l'appelant est par ailleurs autorise sur le tiers du chemin.
     */
    public function test_seules_les_lignes_de_ce_tiers_apparaissent_aucune_fuite_dun_autre_objet(): void
    {
        $autreTiers = Tiers::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'titulaire_id' => $this->commercial->getKey(),
        ]);

        JournalAuditModele::query()->create([
            'utilisateur_id' => $this->commercial->getKey(),
            'action' => 'modification_tiers',
            'objet_type' => 'tiers',
            'objet_id' => $this->tiers->getKey(),
            'avant' => null,
            'apres' => ['ville' => 'Bouake'],
            'ip' => null,
            'date' => now(),
        ]);

        // Meme objet_type='tiers', mais un AUTRE tiers : ne doit pas fuiter.
        JournalAuditModele::query()->create([
            'utilisateur_id' => $this->commercial->getKey(),
            'action' => 'modification_tiers',
            'objet_type' => 'tiers',
            'objet_id' => $autreTiers->getKey(),
            'avant' => null,
            'apres' => ['ville' => 'Yamoussoukro'],
            'ip' => null,
            'date' => now(),
        ]);

        // Un objet DIFFERENT (contact) lie au MEME tiers : hors perimetre de
        // cette mission (objet_type='tiers' uniquement), ne doit pas fuiter.
        JournalAuditModele::query()->create([
            'utilisateur_id' => $this->commercial->getKey(),
            'action' => 'modification_contact',
            'objet_type' => 'contact',
            'objet_id' => $this->tiers->getKey(),
            'avant' => null,
            'apres' => ['nom' => 'Kone'],
            'ip' => null,
            'date' => now(),
        ]);

        $reponse = $this->withHeader('Authorization', 'Bearer '.$this->jeton($this->commercial))
            ->getJson('/api/v1/tiers/'.$this->tiers->getKey().'/journal-audit');

        $reponse->assertOk();
        $reponse->assertJsonCount(1, 'data');
        $reponse->assertJsonPath('data.0.objet_type', 'tiers');
        $reponse->assertJsonPath('data.0.objet_id', $this->tiers->getKey());
        $reponse->assertJsonPath('data.0.apres.ville', 'Bouake');
    }

    /**
     * Minimisation des champs (CLAUDE.md § 4) : ip est ABSENTE de la
     * reponse, et utilisateur ne porte QUE id/nom/prenom — ni email, ni
     * filiale, contrairement a EntreeJournalAudit (API-L1, GET
     * /journal-audit).
     */
    public function test_ip_et_champs_retires_de_utilisateur_napparaissent_pas(): void
    {
        JournalAuditModele::query()->create([
            'utilisateur_id' => $this->commercial->getKey(),
            'action' => 'modification_tiers',
            'objet_type' => 'tiers',
            'objet_id' => $this->tiers->getKey(),
            'avant' => ['effectif' => 1380],
            'apres' => ['effectif' => 1450],
            'ip' => '203.0.113.99',
            'date' => now(),
        ]);

        $reponse = $this->withHeader('Authorization', 'Bearer '.$this->jeton($this->commercial))
            ->getJson('/api/v1/tiers/'.$this->tiers->getKey().'/journal-audit');

        $reponse->assertOk();
        $reponse->assertJsonMissingPath('data.0.ip');
        $reponse->assertJsonMissingPath('data.0.utilisateur.email');
        $reponse->assertJsonMissingPath('data.0.utilisateur.filiale');
        $reponse->assertJsonPath('data.0.utilisateur.nom', $this->commercial->nom);
        $reponse->assertJsonPath('data.0.utilisateur.prenom', $this->commercial->prenom);
    }
}
