<?php

namespace Tests\Feature\Core\Http;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Core\Models\Activite;
use Modules\Core\Models\AffectationPiste;
use Modules\Core\Models\Contact;
use Modules\Core\Models\Equipe;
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
    /**
     * Contrainte « jamais dans le futur » revoquee (audit du 2026-12-02) :
     * une activite planifiee a l'avance est desormais acceptee.
     */
    public function test_une_activite_datee_dans_le_futur_est_acceptee(): void
    {
        $reponse = $this->withHeader('Authorization', 'Bearer '.$this->jeton($this->commercial))
            ->postJson('/api/v1/activites', [
                'tiers_id' => $this->tiers->getKey(),
                'type_activite_id' => $this->typeActivite->getKey(),
                'date_heure' => now()->addDay()->toIso8601String(),
                'objet' => 'Appel de suivi',
            ]);

        $reponse->assertStatus(201);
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

        // Correctif audit-UX F-03 — la fiche detail doit pouvoir afficher le
        // nom du tiers et l'intitule de la piste, pas seulement leurs ID bruts.
        $reponse->assertJsonPath('piste.id', (string) $piste->getKey());
        $reponse->assertJsonPath('piste.titre', $piste->intitule);
        $reponse->assertJsonPath('nom_compte', $this->tiers->raison_sociale);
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
        $this->assertDatabaseHas('core_participant_activite', ['contact_id' => $contact->getKey()]);
        $this->assertDatabaseHas('core_participant_activite', ['utilisateur_id' => $this->commercial->getKey()]);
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

    /**
     * Audit du 2026-12-02 — pas de suppression (RG-22), mais une activite
     * PLANIFIEE peut etre annulee via le meme PATCH, aiguille par le
     * controleur vers EnregistrementActivite::annuler().
     */
    public function test_une_activite_planifiee_est_annulable_via_patch(): void
    {
        $activite = Activite::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'tiers_id' => $this->tiers->getKey(),
            'auteur_id' => $this->commercial->getKey(),
            'statut' => 'planifie',
            'date_heure' => now()->addDay(),
        ]);

        $patch = $this->withHeader('Authorization', 'Bearer '.$this->jeton($this->commercial))
            ->patchJson('/api/v1/activites/'.$activite->getKey(), [
                'statut' => 'annulee',
                'motif_annulation' => 'Client indisponible, report a definir',
            ]);

        $patch->assertOk();
        $patch->assertJsonPath('statut', 'annulee');
        $patch->assertJsonPath('motif_annulation', 'Client indisponible, report a definir');
    }

    public function test_annuler_une_activite_sans_motif_est_refuse_en_422(): void
    {
        $activite = Activite::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'tiers_id' => $this->tiers->getKey(),
            'auteur_id' => $this->commercial->getKey(),
            'statut' => 'planifie',
            'date_heure' => now()->addDay(),
        ]);

        $patch = $this->withHeader('Authorization', 'Bearer '.$this->jeton($this->commercial))
            ->patchJson('/api/v1/activites/'.$activite->getKey(), ['statut' => 'annulee']);

        $patch->assertStatus(422);
    }

    public function test_annuler_une_activite_deja_realisee_est_refuse_en_403(): void
    {
        $activite = Activite::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'tiers_id' => $this->tiers->getKey(),
            'auteur_id' => $this->commercial->getKey(),
            'statut' => 'realisee',
            'date_heure' => now()->subHour(),
        ]);

        $patch = $this->withHeader('Authorization', 'Bearer '.$this->jeton($this->commercial))
            ->patchJson('/api/v1/activites/'.$activite->getKey(), [
                'statut' => 'annulee',
                'motif_annulation' => 'Trop tard',
            ]);

        $patch->assertStatus(403);
        $patch->assertJsonPath('code', 'activite_non_annulable');
    }

    /**
     * Audit du 2026-12-02 — une activite planifiee « en retard » (date
     * passee, jamais confirmee) peut etre confirmee comme realisee via le
     * meme PATCH.
     */
    public function test_une_activite_planifiee_en_retard_est_confirmable_realisee_via_patch(): void
    {
        $activite = Activite::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'tiers_id' => $this->tiers->getKey(),
            'auteur_id' => $this->commercial->getKey(),
            'statut' => 'planifie',
            'date_heure' => now()->subDay(),
        ]);

        $patch = $this->withHeader('Authorization', 'Bearer '.$this->jeton($this->commercial))
            ->patchJson('/api/v1/activites/'.$activite->getKey(), ['statut' => 'realisee']);

        $patch->assertOk();
        $patch->assertJsonPath('statut', 'realisee');
    }

    public function test_confirmer_realisee_une_activite_deja_annulee_est_refuse_en_403(): void
    {
        $activite = Activite::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'tiers_id' => $this->tiers->getKey(),
            'auteur_id' => $this->commercial->getKey(),
            'statut' => 'annulee',
            'date_heure' => now()->subDay(),
        ]);

        $patch = $this->withHeader('Authorization', 'Bearer '.$this->jeton($this->commercial))
            ->patchJson('/api/v1/activites/'.$activite->getKey(), ['statut' => 'realisee']);

        $patch->assertStatus(403);
        $patch->assertJsonPath('code', 'activite_non_realisable');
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

    // -----------------------------------------------------------------
    // GET /activites/{id} — ajout du 2026-12-02 (audit activite-detail) :
    // aucune lecture unitaire n'existait, la fiche detail du front
    // recuperait une page de 100 activites et cherchait la sienne dedans.
    // ActivitePolicy::view() est reutilisee telle quelle (deja livree,
    // jamais appelee par un controleur avant cet ajout).
    // -----------------------------------------------------------------

    public function test_show_rend_lactivite_demandee(): void
    {
        $activite = Activite::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'tiers_id' => $this->tiers->getKey(),
            'type_activite_id' => $this->typeActivite->getKey(),
            'auteur_id' => $this->commercial->getKey(),
            'objet' => 'Appel de qualification',
        ]);

        $reponse = $this->withHeader('Authorization', 'Bearer '.$this->jeton($this->commercial))
            ->getJson('/api/v1/activites/'.$activite->getKey());

        $reponse->assertOk();
        $reponse->assertJsonPath('id', $activite->getKey());
        $reponse->assertJsonPath('objet', 'Appel de qualification');
    }

    public function test_show_refuse_une_activite_hors_perimetre(): void
    {
        $collegue = Utilisateur::factory()->create(['filiale_id' => $this->filiale->getKey()]);
        $collegue->assignRole('commercial');

        $pisteDuCollegueSeul = Piste::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'tiers_id' => $this->tiers->getKey(),
            'porteur_id' => $collegue->getKey(),
        ]);

        $activiteHorsPerimetre = Activite::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'tiers_id' => $this->tiers->getKey(),
            'type_activite_id' => $this->typeActivite->getKey(),
            'piste_id' => $pisteDuCollegueSeul->getKey(),
            'auteur_id' => $collegue->getKey(),
        ]);

        $reponse = $this->withHeader('Authorization', 'Bearer '.$this->jeton($this->commercial))
            ->getJson('/api/v1/activites/'.$activiteHorsPerimetre->getKey());

        $reponse->assertStatus(403);
    }

    public function test_show_dune_activite_inexistante_rend_404(): void
    {
        $reponse = $this->withHeader('Authorization', 'Bearer '.$this->jeton($this->commercial))
            ->getJson('/api/v1/activites/999999');

        $reponse->assertStatus(404);
    }

    public function test_filtre_du_au_incoherent_est_refuse(): void
    {
        $reponse = $this->withHeader('Authorization', 'Bearer '.$this->jeton($this->commercial))
            ->getJson('/api/v1/activites?du=2026-06-10&au=2026-06-01');

        $reponse->assertStatus(422);
    }

    /**
     * BUG DE SECURITE CORRIGE (fuite entre collegues de la meme filiale) —
     * sans filtre, un commercial ne doit recevoir que ses propres activites
     * et celles des pistes ou il est porteur ou co-commercial actif, jamais
     * celles d'un collegue de la meme filiale sur une piste ou il
     * n'intervient pas. Modules\Core\Models\Activite::visiblesPar().
     */
    public function test_un_commercial_sans_filtre_ne_voit_que_ses_propres_activites(): void
    {
        $collegue = Utilisateur::factory()->create(['filiale_id' => $this->filiale->getKey()]);
        $collegue->assignRole('commercial');

        $pisteOuJeSuisPorteur = Piste::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'tiers_id' => $this->tiers->getKey(),
            'porteur_id' => $this->commercial->getKey(),
        ]);

        $pisteOuJeSuisCoCommercial = Piste::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'tiers_id' => $this->tiers->getKey(),
            'porteur_id' => $collegue->getKey(),
        ]);
        AffectationPiste::factory()->coCommercial()->create([
            'filiale_id' => $this->filiale->getKey(),
            'piste_id' => $pisteOuJeSuisCoCommercial->getKey(),
            'utilisateur_id' => $this->commercial->getKey(),
        ]);

        $pisteDuCollegueSeul = Piste::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'tiers_id' => $this->tiers->getKey(),
            'porteur_id' => $collegue->getKey(),
        ]);

        $jeSuisAuteurSansPiste = Activite::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'tiers_id' => $this->tiers->getKey(),
            'type_activite_id' => $this->typeActivite->getKey(),
            'auteur_id' => $this->commercial->getKey(),
        ]);

        $collegueSurMaPisteDontJeSuisPorteur = Activite::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'tiers_id' => $this->tiers->getKey(),
            'type_activite_id' => $this->typeActivite->getKey(),
            'piste_id' => $pisteOuJeSuisPorteur->getKey(),
            'auteur_id' => $collegue->getKey(),
        ]);

        $collegueSurPisteOuJeSuisCoCommercial = Activite::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'tiers_id' => $this->tiers->getKey(),
            'type_activite_id' => $this->typeActivite->getKey(),
            'piste_id' => $pisteOuJeSuisCoCommercial->getKey(),
            'auteur_id' => $collegue->getKey(),
        ]);

        $activiteHorsPerimetre = Activite::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'tiers_id' => $this->tiers->getKey(),
            'type_activite_id' => $this->typeActivite->getKey(),
            'piste_id' => $pisteDuCollegueSeul->getKey(),
            'auteur_id' => $collegue->getKey(),
        ]);

        $reponse = $this->withHeader('Authorization', 'Bearer '.$this->jeton($this->commercial))
            ->getJson('/api/v1/activites');

        $reponse->assertOk();
        $ids = array_column($reponse->json('data'), 'id');

        $this->assertContains($jeSuisAuteurSansPiste->getKey(), $ids);
        $this->assertContains($collegueSurMaPisteDontJeSuisPorteur->getKey(), $ids);
        $this->assertContains($collegueSurPisteOuJeSuisCoCommercial->getKey(), $ids);
        $this->assertNotContains($activiteHorsPerimetre->getKey(), $ids, 'Fuite entre collegues de la meme filiale : non corrigee.');
        $this->assertSame(3, $reponse->json('meta.total'));
    }

    /**
     * BUG DE SECURITE CORRIGE — un responsable_commercial ne voit, sans
     * filtre, que les activites de SON equipe (derivee de l'auteur ou des
     * intervenants actifs de la piste rattachee), pas celles d'une autre
     * equipe de la meme filiale.
     */
    public function test_un_responsable_commercial_sans_filtre_ne_voit_que_lequipe_de_son_equipe(): void
    {
        $equipeA = Equipe::factory()->for($this->filiale, 'filiale')->create();
        $equipeB = Equipe::factory()->for($this->filiale, 'filiale')->create();

        $responsable = Utilisateur::factory()->create(['filiale_id' => $this->filiale->getKey(), 'equipe_id' => $equipeA->getKey()]);
        $responsable->assignRole('responsable_commercial');

        $membreEquipeA = Utilisateur::factory()->create(['filiale_id' => $this->filiale->getKey(), 'equipe_id' => $equipeA->getKey()]);
        $membreEquipeB = Utilisateur::factory()->create(['filiale_id' => $this->filiale->getKey(), 'equipe_id' => $equipeB->getKey()]);

        $pisteDeLequipeA = Piste::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'tiers_id' => $this->tiers->getKey(),
            'porteur_id' => $membreEquipeA->getKey(),
        ]);

        $pisteDeLequipeB = Piste::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'tiers_id' => $this->tiers->getKey(),
            'porteur_id' => $membreEquipeB->getKey(),
        ]);

        $activiteDeLequipeAParAuteur = Activite::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'tiers_id' => $this->tiers->getKey(),
            'type_activite_id' => $this->typeActivite->getKey(),
            'auteur_id' => $membreEquipeA->getKey(),
        ]);

        $activiteDeLequipeAParPiste = Activite::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'tiers_id' => $this->tiers->getKey(),
            'type_activite_id' => $this->typeActivite->getKey(),
            'piste_id' => $pisteDeLequipeA->getKey(),
            'auteur_id' => $membreEquipeB->getKey(),
        ]);

        $activiteDeLequipeB = Activite::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'tiers_id' => $this->tiers->getKey(),
            'type_activite_id' => $this->typeActivite->getKey(),
            'piste_id' => $pisteDeLequipeB->getKey(),
            'auteur_id' => $membreEquipeB->getKey(),
        ]);

        $reponse = $this->withHeader('Authorization', 'Bearer '.$this->jeton($responsable))
            ->getJson('/api/v1/activites');

        $reponse->assertOk();
        $ids = array_column($reponse->json('data'), 'id');

        $this->assertContains($activiteDeLequipeAParAuteur->getKey(), $ids);
        $this->assertContains($activiteDeLequipeAParPiste->getKey(), $ids);
        $this->assertNotContains($activiteDeLequipeB->getKey(), $ids, 'Fuite vers une autre equipe de la meme filiale : non corrigee.');
        $this->assertSame(2, $reponse->json('meta.total'));
    }

    /**
     * admin_groupe : nature Commerciale, ensemble VIDE partout dans ce
     * module (Utilisateur::perimetreCommercial(), ActivitePolicy::view()).
     * La LISTE doit refleter la meme absence d'octroi.
     */
    public function test_un_admin_groupe_sans_filtre_ne_voit_aucune_activite(): void
    {
        $admin = Utilisateur::factory()->compteGroupe()->create();
        $admin->assignRole('admin_groupe');

        Activite::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'tiers_id' => $this->tiers->getKey(),
            'type_activite_id' => $this->typeActivite->getKey(),
            'auteur_id' => $this->commercial->getKey(),
        ]);

        $reponse = $this->withHeader('Authorization', 'Bearer '.$this->jeton($admin))
            ->getJson('/api/v1/activites');

        $reponse->assertOk();
        $this->assertSame([], $reponse->json('data'));
        $this->assertSame(0, $reponse->json('meta.total'));
    }
}
