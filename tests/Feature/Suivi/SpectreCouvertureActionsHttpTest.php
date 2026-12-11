<?php

namespace Tests\Feature\Suivi;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Modules\Core\Models\Activite;
use Modules\Core\Models\Contact;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\FonctionDecisionnelle;
use Modules\Core\Models\Groupe;
use Modules\Core\Models\ModuleFiliale;
use Modules\Core\Models\ParticipantActivite;
use Modules\Core\Models\Piste;
use Modules\Core\Models\Tiers;
use Modules\Core\Models\Utilisateur;
use Modules\Suivi\Models\ActionSuivi;
use Modules\Suivi\Models\SpectreDecision;
use Modules\Suivi\Models\SpectrePiste;
use Tests\Support\CreeLesRoles;
use Tests\TestCase;

/**
 * Mission BACKEND-L3c2 — couche HTTP restante du module suivi : GET/PUT
 * /suivi/tiers/{id}/spectre, GET/PUT /suivi/pistes/{id}/spectre,
 * GET /suivi/pistes/{id}/couverture, GET/POST /suivi/actions,
 * PATCH /suivi/actions/{id}, POST /suivi/actions/{id}/realiser.
 *
 * RG-07, RG-08, RG-09, RG-12, RG-22, ADR-L3-01 a ADR-L3-04. Preuves
 * exigees : 404 sur module inactif (jamais 403), cloisonnement par
 * filiale, RG-08 (l'ajustement d'une piste ne remonte jamais sur le
 * tiers, et reciproquement), invariant de couverture (couverture est null
 * SI ET SEULEMENT SI poids_total vaut 0).
 */
class SpectreCouvertureActionsHttpTest extends TestCase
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

        $this->activerModuleSuivi($this->filialeA);
        $this->activerModuleSuivi($this->filialeB);
    }

    private function activerModuleSuivi(Filiale $filiale): void
    {
        ModuleFiliale::query()->create(['filiale_id' => $filiale->getKey(), 'module' => 'suivi', 'actif' => true]);
    }

    private function jeton(Utilisateur $utilisateur): string
    {
        return $utilisateur->createToken('api')->plainTextToken;
    }

    /**
     * Illuminate\Auth\RequestGuard memoise le PREMIER utilisateur resolu
     * pour la duree de vie du garde (convention deja etablie par
     * PortefeuillesHttpTest, TiersHttpTest...).
     */
    private function requeteAvec(Utilisateur $utilisateur, ?int $filialeContexte = null): static
    {
        Auth::forgetGuards();

        $requete = $this->withHeader('Authorization', 'Bearer '.$this->jeton($utilisateur));

        if ($filialeContexte !== null) {
            $requete = $requete->withHeader('X-Filiale-Id', (string) $filialeContexte);
        }

        return $requete;
    }

    // -----------------------------------------------------------------
    // 404 sur module inactif, JAMAIS 403 (RGL1-02, CA-18, OWASP A01).
    // -----------------------------------------------------------------

    public function test_module_suivi_inactif_rend_404_jamais_403_sur_le_spectre_du_tiers(): void
    {
        $filiale = Filiale::factory()->for($this->groupe)->create();
        // Aucune ligne core_module_filiale : vaut inactive.
        $tiers = Tiers::factory()->create(['filiale_id' => $filiale->getKey()]);
        $utilisateur = Utilisateur::factory()->create(['filiale_id' => $filiale->getKey()]);
        $utilisateur->assignRole('commercial');

        $reponse = $this->requeteAvec($utilisateur)->getJson('/api/v1/suivi/tiers/'.$tiers->getKey().'/spectre');

        $reponse->assertStatus(404);
    }

    public function test_module_suivi_explicitement_desactive_rend_404_jamais_403_sur_la_couverture(): void
    {
        $filiale = Filiale::factory()->for($this->groupe)->create();
        ModuleFiliale::query()->create(['filiale_id' => $filiale->getKey(), 'module' => 'suivi', 'actif' => false]);
        $tiers = Tiers::factory()->create(['filiale_id' => $filiale->getKey()]);
        $piste = Piste::factory()->create(['filiale_id' => $filiale->getKey(), 'tiers_id' => $tiers->getKey()]);
        $utilisateur = Utilisateur::factory()->create(['filiale_id' => $filiale->getKey()]);
        $utilisateur->assignRole('dg_filiale');

        $reponse = $this->requeteAvec($utilisateur)->getJson('/api/v1/suivi/pistes/'.$piste->getKey().'/couverture');

        $reponse->assertStatus(404);
    }

    public function test_module_suivi_inactif_rend_404_jamais_403_sur_la_creation_d_action(): void
    {
        $filiale = Filiale::factory()->for($this->groupe)->create();
        $utilisateur = Utilisateur::factory()->create(['filiale_id' => $filiale->getKey()]);
        $utilisateur->assignRole('commercial');

        $reponse = $this->requeteAvec($utilisateur)->postJson('/api/v1/suivi/actions', [
            'libelle' => 'Rappeler le client',
            'echeance' => now()->addDays(5)->toDateString(),
            'responsable_id' => $utilisateur->getKey(),
        ]);

        $reponse->assertStatus(404);
    }

    // -----------------------------------------------------------------
    // Cloisonnement par filiale.
    // -----------------------------------------------------------------

    public function test_cloisonnement_par_filiale_sur_le_spectre_du_tiers(): void
    {
        $tiersB = Tiers::factory()->create(['filiale_id' => $this->filialeB->getKey()]);

        $commercialA = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $commercialA->assignRole('commercial');

        $reponse = $this->requeteAvec($commercialA)->getJson('/api/v1/suivi/tiers/'.$tiersB->getKey().'/spectre');

        // Le Global Scope de nature Commerciale rend le tiers d'une autre
        // filiale INVISIBLE : findOrFail echoue avant meme la Policy, donc
        // 404 — jamais une fuite de donnee inter-filiale.
        $reponse->assertStatus(404);
    }

    public function test_cloisonnement_par_filiale_sur_la_liste_des_actions(): void
    {
        $tiersA = Tiers::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $pisteA = Piste::factory()->create(['filiale_id' => $this->filialeA->getKey(), 'tiers_id' => $tiersA->getKey()]);
        $responsableA = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        ActionSuivi::factory()->create([
            'filiale_id' => $this->filialeA->getKey(),
            'piste_id' => $pisteA->getKey(),
            'responsable_id' => $responsableA->getKey(),
        ]);

        $tiersB = Tiers::factory()->create(['filiale_id' => $this->filialeB->getKey()]);
        $pisteB = Piste::factory()->create(['filiale_id' => $this->filialeB->getKey(), 'tiers_id' => $tiersB->getKey()]);
        $responsableB = Utilisateur::factory()->create(['filiale_id' => $this->filialeB->getKey()]);
        ActionSuivi::factory()->create([
            'filiale_id' => $this->filialeB->getKey(),
            'piste_id' => $pisteB->getKey(),
            'responsable_id' => $responsableB->getKey(),
        ]);

        $dgA = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $dgA->assignRole('dg_filiale');

        $reponse = $this->requeteAvec($dgA)->getJson('/api/v1/suivi/actions');

        $reponse->assertOk();
        $donnees = $reponse->json('data');
        $this->assertCount(1, $donnees);
        $this->assertSame($this->filialeA->getKey(), $donnees[0]['filiale_id']);
    }

    // -----------------------------------------------------------------
    // Fiche piste (ecran 53, Frontend-crm) — filtre piste_id sur
    // GET /suivi/actions : RESTREINT l'ensemble deja autorise par
    // ActionSuiviPolicy/visiblesPar, ne l'elargit jamais (meme patron que
    // responsable_id, docs/api.md ligne 113).
    // -----------------------------------------------------------------

    public function test_filtre_piste_id_restreint_aux_actions_de_la_piste_demandee(): void
    {
        $tiers = Tiers::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $responsable = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey()]);

        $pisteDemandee = Piste::factory()->create(['filiale_id' => $this->filialeA->getKey(), 'tiers_id' => $tiers->getKey()]);
        $autrePiste = Piste::factory()->create(['filiale_id' => $this->filialeA->getKey(), 'tiers_id' => $tiers->getKey()]);

        $actionDemandee = ActionSuivi::factory()->create([
            'filiale_id' => $this->filialeA->getKey(),
            'piste_id' => $pisteDemandee->getKey(),
            'responsable_id' => $responsable->getKey(),
        ]);
        ActionSuivi::factory()->create([
            'filiale_id' => $this->filialeA->getKey(),
            'piste_id' => $autrePiste->getKey(),
            'responsable_id' => $responsable->getKey(),
        ]);

        $dgA = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $dgA->assignRole('dg_filiale');

        $reponse = $this->requeteAvec($dgA)->getJson('/api/v1/suivi/actions?piste_id='.$pisteDemandee->getKey());

        $reponse->assertOk();
        $donnees = $reponse->json('data');
        $this->assertCount(1, $donnees);
        $this->assertSame($actionDemandee->getKey(), $donnees[0]['id']);
        $this->assertSame($pisteDemandee->getKey(), $donnees[0]['piste']['id']);
    }

    public function test_filtre_piste_id_hors_perimetre_rend_une_page_vide_jamais_une_erreur(): void
    {
        $tiersA = Tiers::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $pisteA = Piste::factory()->create(['filiale_id' => $this->filialeA->getKey(), 'tiers_id' => $tiersA->getKey()]);
        $responsableA = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        ActionSuivi::factory()->create([
            'filiale_id' => $this->filialeA->getKey(),
            'piste_id' => $pisteA->getKey(),
            'responsable_id' => $responsableA->getKey(),
        ]);

        // Piste d'une AUTRE filiale, avec sa propre action : hors perimetre
        // de dgA, qui ne supervise que filialeA.
        $tiersB = Tiers::factory()->create(['filiale_id' => $this->filialeB->getKey()]);
        $pisteB = Piste::factory()->create(['filiale_id' => $this->filialeB->getKey(), 'tiers_id' => $tiersB->getKey()]);
        $responsableB = Utilisateur::factory()->create(['filiale_id' => $this->filialeB->getKey()]);
        ActionSuivi::factory()->create([
            'filiale_id' => $this->filialeB->getKey(),
            'piste_id' => $pisteB->getKey(),
            'responsable_id' => $responsableB->getKey(),
        ]);

        $dgA = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $dgA->assignRole('dg_filiale');

        $reponse = $this->requeteAvec($dgA)->getJson('/api/v1/suivi/actions?piste_id='.$pisteB->getKey());

        $reponse->assertOk();
        $this->assertSame([], $reponse->json('data'));
    }

    // -----------------------------------------------------------------
    // GET /suivi/actions?activite_id= — ajout du 2026-12-02 (audit
    // activite-detail) : UN SEUL parametre, qui matche SOIT
    // activite_origine_id SOIT activite_realisation_id (OR), les deux sens
    // du lien etant « lies a cette activite » du point de vue de sa fiche.
    // -----------------------------------------------------------------

    public function test_filtre_activite_id_retrouve_laction_declenchee_par_cette_activite(): void
    {
        $tiers = Tiers::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $responsable = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $auteur = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey()]);

        $activite = Activite::factory()->create([
            'filiale_id' => $this->filialeA->getKey(),
            'tiers_id' => $tiers->getKey(),
            'auteur_id' => $auteur->getKey(),
        ]);

        $actionDeclenchee = ActionSuivi::factory()->create([
            'filiale_id' => $this->filialeA->getKey(),
            'responsable_id' => $responsable->getKey(),
            'activite_origine_id' => $activite->getKey(),
        ]);
        ActionSuivi::factory()->create([
            'filiale_id' => $this->filialeA->getKey(),
            'responsable_id' => $responsable->getKey(),
        ]);

        $dgA = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $dgA->assignRole('dg_filiale');

        $reponse = $this->requeteAvec($dgA)->getJson('/api/v1/suivi/actions?activite_id='.$activite->getKey());

        $reponse->assertOk();
        $donnees = $reponse->json('data');
        $this->assertCount(1, $donnees);
        $this->assertSame($actionDeclenchee->getKey(), $donnees[0]['id']);
        $this->assertSame($activite->getKey(), $donnees[0]['activite_origine_id']);
    }

    public function test_filtre_activite_id_retrouve_aussi_laction_realisee_via_cette_activite(): void
    {
        $tiers = Tiers::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $responsable = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $auteur = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey()]);

        $activite = Activite::factory()->create([
            'filiale_id' => $this->filialeA->getKey(),
            'tiers_id' => $tiers->getKey(),
            'auteur_id' => $auteur->getKey(),
        ]);

        $actionRealisee = ActionSuivi::factory()->create([
            'filiale_id' => $this->filialeA->getKey(),
            'responsable_id' => $responsable->getKey(),
            'statut' => 'realisee',
            'activite_realisation_id' => $activite->getKey(),
        ]);

        $dgA = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $dgA->assignRole('dg_filiale');

        $reponse = $this->requeteAvec($dgA)->getJson('/api/v1/suivi/actions?activite_id='.$activite->getKey());

        $reponse->assertOk();
        $donnees = $reponse->json('data');
        $this->assertCount(1, $donnees);
        $this->assertSame($actionRealisee->getKey(), $donnees[0]['id']);
        $this->assertSame($activite->getKey(), $donnees[0]['activite_realisation_id']);
    }

    // -----------------------------------------------------------------
    // RG-08 — l'ajustement du spectre d'une piste ne remonte JAMAIS sur le
    // tiers, et reciproquement : les deux tables n'ont aucune cle
    // etrangere entre elles.
    // -----------------------------------------------------------------

    public function test_rg08_le_remplacement_du_spectre_de_la_piste_ne_modifie_pas_celui_du_tiers(): void
    {
        $tiers = Tiers::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $fonction1 = FonctionDecisionnelle::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $fonction2 = FonctionDecisionnelle::factory()->create(['filiale_id' => $this->filialeA->getKey()]);

        SpectreDecision::factory()->create([
            'filiale_id' => $this->filialeA->getKey(),
            'tiers_id' => $tiers->getKey(),
            'fonction_decisionnelle_id' => $fonction1->getKey(),
            'contact_id' => null,
            'poids' => 2,
        ]);
        SpectreDecision::factory()->create([
            'filiale_id' => $this->filialeA->getKey(),
            'tiers_id' => $tiers->getKey(),
            'fonction_decisionnelle_id' => $fonction2->getKey(),
            'contact_id' => null,
            'poids' => 3,
        ]);

        $dgA = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $dgA->assignRole('dg_filiale');

        // La creation de la piste COPIE le spectre du tiers (ADR-L3-04) :
        // les deux tables partent identiques, puis vivent separement.
        $piste = Piste::factory()->create(['filiale_id' => $this->filialeA->getKey(), 'tiers_id' => $tiers->getKey()]);
        $this->assertSame(2, SpectrePiste::query()->where('piste_id', $piste->getKey())->count());

        $reponse = $this->requeteAvec($dgA)->putJson('/api/v1/suivi/pistes/'.$piste->getKey().'/spectre', [
            'lignes' => [
                ['fonction_decisionnelle_id' => $fonction1->getKey(), 'contact_id' => null, 'poids' => 4],
            ],
        ]);

        $reponse->assertOk();
        $this->assertCount(1, $reponse->json('data'));

        // RG-08 : le tiers garde ses DEUX lignes d'origine, poids inchanges.
        $lignesTiers = SpectreDecision::query()->where('tiers_id', $tiers->getKey())->orderBy('id')->get();
        $this->assertCount(2, $lignesTiers);
        $this->assertSame(2, $lignesTiers[0]->poids);
        $this->assertSame(3, $lignesTiers[1]->poids);
    }

    public function test_rg08_le_remplacement_du_spectre_du_tiers_ne_modifie_pas_celui_de_la_piste(): void
    {
        $tiers = Tiers::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $fonction = FonctionDecisionnelle::factory()->create(['filiale_id' => $this->filialeA->getKey()]);

        SpectreDecision::factory()->create([
            'filiale_id' => $this->filialeA->getKey(),
            'tiers_id' => $tiers->getKey(),
            'fonction_decisionnelle_id' => $fonction->getKey(),
            'contact_id' => null,
            'poids' => 2,
        ]);

        $dgA = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $dgA->assignRole('dg_filiale');

        $piste = Piste::factory()->create(['filiale_id' => $this->filialeA->getKey(), 'tiers_id' => $tiers->getKey()]);
        $this->assertSame(1, SpectrePiste::query()->where('piste_id', $piste->getKey())->count());

        $reponse = $this->requeteAvec($dgA)->putJson('/api/v1/suivi/tiers/'.$tiers->getKey().'/spectre', [
            'lignes' => [],
        ]);

        $reponse->assertOk();
        $this->assertSame([], $reponse->json('data'));

        // RG-08 (reciproque) : la piste garde sa ligne copiee, poids
        // inchange — ce PUT n'ecrit rien dans suivi_spectre_piste.
        $lignesPiste = SpectrePiste::query()->where('piste_id', $piste->getKey())->get();
        $this->assertCount(1, $lignesPiste);
        $this->assertSame(2, $lignesPiste[0]->poids);
    }

    // -----------------------------------------------------------------
    // Invariant de couverture (RG-09) : couverture est null SI ET
    // SEULEMENT SI poids_total vaut 0.
    // -----------------------------------------------------------------

    public function test_couverture_est_null_quand_le_spectre_de_la_piste_est_vide(): void
    {
        $tiers = Tiers::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $piste = Piste::factory()->create(['filiale_id' => $this->filialeA->getKey(), 'tiers_id' => $tiers->getKey()]);
        $dgA = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $dgA->assignRole('dg_filiale');

        $reponse = $this->requeteAvec($dgA)->getJson('/api/v1/suivi/pistes/'.$piste->getKey().'/couverture');

        $reponse->assertOk();
        $reponse->assertJson(['couverture' => null, 'decideurs_vus' => 0, 'poids_total' => 0]);
    }

    public function test_couverture_est_null_quand_le_spectre_est_entierement_de_poids_zero(): void
    {
        $tiers = Tiers::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $piste = Piste::factory()->create(['filiale_id' => $this->filialeA->getKey(), 'tiers_id' => $tiers->getKey()]);
        $fonction = FonctionDecisionnelle::factory()->create(['filiale_id' => $this->filialeA->getKey()]);

        SpectrePiste::factory()->create([
            'filiale_id' => $this->filialeA->getKey(),
            'piste_id' => $piste->getKey(),
            'fonction_decisionnelle_id' => $fonction->getKey(),
            'contact_id' => null,
            'poids' => 0,
        ]);

        $dgA = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $dgA->assignRole('dg_filiale');

        $reponse = $this->requeteAvec($dgA)->getJson('/api/v1/suivi/pistes/'.$piste->getKey().'/couverture');

        $reponse->assertOk();
        $reponse->assertJson(['couverture' => null, 'decideurs_vus' => 0, 'poids_total' => 0]);
    }

    public function test_couverture_mesuree_a_zero_quand_le_spectre_est_renseigne_mais_personne_rencontre(): void
    {
        $tiers = Tiers::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $piste = Piste::factory()->create(['filiale_id' => $this->filialeA->getKey(), 'tiers_id' => $tiers->getKey()]);
        $fonction = FonctionDecisionnelle::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $contact = Contact::factory()->create(['filiale_id' => $this->filialeA->getKey(), 'tiers_id' => $tiers->getKey()]);

        SpectrePiste::factory()->create([
            'filiale_id' => $this->filialeA->getKey(),
            'piste_id' => $piste->getKey(),
            'fonction_decisionnelle_id' => $fonction->getKey(),
            'contact_id' => $contact->getKey(),
            'poids' => 3,
        ]);

        $dgA = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $dgA->assignRole('dg_filiale');

        $reponse = $this->requeteAvec($dgA)->getJson('/api/v1/suivi/pistes/'.$piste->getKey().'/couverture');

        $reponse->assertOk();
        // MESUREE A ZERO ('0.0000'), PAS INDEFINIE (null) : le spectre
        // existe (poids_total = 3), mais aucun decideur n'a ete rencontre.
        $reponse->assertJson(['couverture' => '0.0000', 'decideurs_vus' => 0, 'poids_total' => 3]);
        $this->assertIsString($reponse->json('couverture'));
    }

    public function test_couverture_ratio_en_chaine_a_quatre_decimales_jamais_un_nombre(): void
    {
        $tiers = Tiers::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $piste = Piste::factory()->create(['filiale_id' => $this->filialeA->getKey(), 'tiers_id' => $tiers->getKey()]);

        $fonctionRencontree = FonctionDecisionnelle::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $contactRencontre = Contact::factory()->create(['filiale_id' => $this->filialeA->getKey(), 'tiers_id' => $tiers->getKey()]);
        SpectrePiste::factory()->create([
            'filiale_id' => $this->filialeA->getKey(),
            'piste_id' => $piste->getKey(),
            'fonction_decisionnelle_id' => $fonctionRencontree->getKey(),
            'contact_id' => $contactRencontre->getKey(),
            'poids' => 2,
        ]);

        $fonctionNonRencontree = FonctionDecisionnelle::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        SpectrePiste::factory()->create([
            'filiale_id' => $this->filialeA->getKey(),
            'piste_id' => $piste->getKey(),
            'fonction_decisionnelle_id' => $fonctionNonRencontree->getKey(),
            'contact_id' => null,
            'poids' => 2,
        ]);

        $auteur = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $activite = Activite::factory()->create([
            'filiale_id' => $this->filialeA->getKey(),
            'tiers_id' => $tiers->getKey(),
            'piste_id' => $piste->getKey(),
            'auteur_id' => $auteur->getKey(),
        ]);
        ParticipantActivite::query()->create([
            'filiale_id' => $this->filialeA->getKey(),
            'activite_id' => $activite->getKey(),
            'contact_id' => $contactRencontre->getKey(),
        ]);

        $dgA = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $dgA->assignRole('dg_filiale');

        $reponse = $this->requeteAvec($dgA)->getJson('/api/v1/suivi/pistes/'.$piste->getKey().'/couverture');

        $reponse->assertOk();
        // numerateur = 2 (le decideur rencontre), denominateur = 4 (2 + 2).
        $reponse->assertJson(['couverture' => '0.5000', 'decideurs_vus' => 1, 'poids_total' => 4]);
        $this->assertMatchesRegularExpression('/^[01]\.\d{4}$/', $reponse->json('couverture'));
    }

    // -----------------------------------------------------------------
    // RG-07 : poids hors bornes (0..4) est refuse par le SERVICE, AVEC
    // code — la FormRequest ne verifie que la forme (poids non entier).
    // -----------------------------------------------------------------

    public function test_poids_hors_bornes_rend_422_avec_code_metier(): void
    {
        $tiers = Tiers::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $fonction = FonctionDecisionnelle::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $dgA = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $dgA->assignRole('dg_filiale');

        $reponse = $this->requeteAvec($dgA)->putJson('/api/v1/suivi/tiers/'.$tiers->getKey().'/spectre', [
            'lignes' => [
                ['fonction_decisionnelle_id' => $fonction->getKey(), 'contact_id' => null, 'poids' => 5],
            ],
        ]);

        $reponse->assertStatus(422);
        $reponse->assertJsonPath('code', 'poids_hors_bornes');
    }

    public function test_poids_non_entier_rend_422_de_forme_sans_code(): void
    {
        $tiers = Tiers::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $fonction = FonctionDecisionnelle::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $dgA = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $dgA->assignRole('dg_filiale');

        $reponse = $this->requeteAvec($dgA)->putJson('/api/v1/suivi/tiers/'.$tiers->getKey().'/spectre', [
            'lignes' => [
                ['fonction_decisionnelle_id' => $fonction->getKey(), 'contact_id' => null, 'poids' => 'haute'],
            ],
        ]);

        $reponse->assertStatus(422);
        $this->assertArrayNotHasKey('code', $reponse->json());
    }

    public function test_lignes_vide_est_accepte_et_vide_le_spectre(): void
    {
        $tiers = Tiers::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $fonction = FonctionDecisionnelle::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        SpectreDecision::factory()->create([
            'filiale_id' => $this->filialeA->getKey(),
            'tiers_id' => $tiers->getKey(),
            'fonction_decisionnelle_id' => $fonction->getKey(),
            'poids' => 1,
        ]);
        $dgA = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $dgA->assignRole('dg_filiale');

        $reponse = $this->requeteAvec($dgA)->putJson('/api/v1/suivi/tiers/'.$tiers->getKey().'/spectre', [
            'lignes' => [],
        ]);

        $reponse->assertOk();
        $reponse->assertJson(['data' => []]);
        $this->assertSame(0, SpectreDecision::query()->where('tiers_id', $tiers->getKey())->count());
    }

    // -----------------------------------------------------------------
    // par_page plafonne a 100, ramene et non rejete (ARCHI-L3 standards).
    // -----------------------------------------------------------------

    public function test_par_page_est_plafonne_a_100_et_non_rejete_sur_les_actions(): void
    {
        $utilisateur = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $utilisateur->assignRole('commercial');

        $reponse = $this->requeteAvec($utilisateur)->getJson('/api/v1/suivi/actions?par_page=500');

        $reponse->assertOk();
        $reponse->assertJsonPath('meta.par_page', 100);
    }

    // -----------------------------------------------------------------
    // Actions de suivi : creation, rattachement obligatoire, cycle de vie.
    // -----------------------------------------------------------------

    public function test_creation_d_une_action_sans_piste_ni_affectation_rend_422_avec_code(): void
    {
        $utilisateur = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $utilisateur->assignRole('commercial');

        $reponse = $this->requeteAvec($utilisateur)->postJson('/api/v1/suivi/actions', [
            'libelle' => 'Action sans rattachement',
            'echeance' => now()->addDays(3)->toDateString(),
            'responsable_id' => $utilisateur->getKey(),
        ]);

        $reponse->assertStatus(422);
        $reponse->assertJsonPath('code', 'action_sans_rattachement');
    }

    public function test_cycle_de_vie_complet_d_une_action(): void
    {
        $tiers = Tiers::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $commercial = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $commercial->assignRole('commercial');
        $piste = Piste::factory()->create([
            'filiale_id' => $this->filialeA->getKey(),
            'tiers_id' => $tiers->getKey(),
            'porteur_id' => $commercial->getKey(),
        ]);

        // 1. Creation.
        $reponse = $this->requeteAvec($commercial)->postJson('/api/v1/suivi/actions', [
            'piste_id' => $piste->getKey(),
            'libelle' => 'Relancer le client',
            'echeance' => now()->addDays(5)->toDateString(),
            'responsable_id' => $commercial->getKey(),
        ]);
        $reponse->assertStatus(201);
        $reponse->assertJsonPath('statut', 'a_faire');
        $reponse->assertJsonPath('nb_reports', 0);
        $reponse->assertJsonPath('responsable.id', $commercial->getKey());
        $actionId = $reponse->json('id');

        // 2. Report (RG-12) : nb_reports incremente, statut en_cours.
        $reponse = $this->requeteAvec($commercial)->patchJson('/api/v1/suivi/actions/'.$actionId, [
            'echeance' => now()->addDays(10)->toDateString(),
        ]);
        $reponse->assertOk();
        $reponse->assertJsonPath('statut', 'en_cours');
        $reponse->assertJsonPath('nb_reports', 1);

        // 3. Modification (libelle) sans toucher au statut ni a l'echeance.
        $reponse = $this->requeteAvec($commercial)->patchJson('/api/v1/suivi/actions/'.$actionId, [
            'libelle' => 'Relancer le client - urgent',
        ]);
        $reponse->assertOk();
        $reponse->assertJsonPath('libelle', 'Relancer le client - urgent');
        $reponse->assertJsonPath('nb_reports', 1);

        // 4. Realisation.
        $reponse = $this->requeteAvec($commercial)->postJson('/api/v1/suivi/actions/'.$actionId.'/realiser');
        $reponse->assertOk();
        $reponse->assertJsonPath('statut', 'realisee');

        // 5. Toute operation ulterieure rend 409 (action deja terminee).
        $reponse = $this->requeteAvec($commercial)->postJson('/api/v1/suivi/actions/'.$actionId.'/realiser');
        $reponse->assertStatus(409);
        $reponse->assertJsonPath('code', 'action_deja_realisee');
    }

    public function test_annulation_exige_un_motif_et_refuse_tout_autre_champ(): void
    {
        $tiers = Tiers::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $commercial = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $commercial->assignRole('commercial');
        $piste = Piste::factory()->create([
            'filiale_id' => $this->filialeA->getKey(),
            'tiers_id' => $tiers->getKey(),
            'porteur_id' => $commercial->getKey(),
        ]);
        $action = ActionSuivi::factory()->create([
            'filiale_id' => $this->filialeA->getKey(),
            'piste_id' => $piste->getKey(),
            'responsable_id' => $commercial->getKey(),
        ]);

        // Sans motif : 422 de forme.
        $reponse = $this->requeteAvec($commercial)->patchJson('/api/v1/suivi/actions/'.$action->getKey(), [
            'statut' => 'annulee',
        ]);
        $reponse->assertStatus(422);

        // Annulation cumulee avec un autre champ : 422 de forme.
        $reponse = $this->requeteAvec($commercial)->patchJson('/api/v1/suivi/actions/'.$action->getKey(), [
            'statut' => 'annulee',
            'motif' => 'Compte perdu',
            'libelle' => 'Nouvelle intitule',
        ]);
        $reponse->assertStatus(422);

        // Annulation seule, avec motif : acceptee.
        $reponse = $this->requeteAvec($commercial)->patchJson('/api/v1/suivi/actions/'.$action->getKey(), [
            'statut' => 'annulee',
            'motif' => 'Compte perdu',
        ]);
        $reponse->assertOk();
        $reponse->assertJsonPath('statut', 'annulee');
        $reponse->assertJsonPath('motif', 'Compte perdu');
    }

    public function test_corps_vide_sur_le_patch_action_rend_422(): void
    {
        $tiers = Tiers::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $commercial = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $commercial->assignRole('commercial');
        $piste = Piste::factory()->create([
            'filiale_id' => $this->filialeA->getKey(),
            'tiers_id' => $tiers->getKey(),
            'porteur_id' => $commercial->getKey(),
        ]);
        $action = ActionSuivi::factory()->create([
            'filiale_id' => $this->filialeA->getKey(),
            'piste_id' => $piste->getKey(),
            'responsable_id' => $commercial->getKey(),
        ]);

        $reponse = $this->requeteAvec($commercial)->patchJson('/api/v1/suivi/actions/'.$action->getKey(), []);

        $reponse->assertStatus(422);
    }

    // -----------------------------------------------------------------
    // ADR-L3-05/RG-22 : aucune route DELETE.
    // -----------------------------------------------------------------

    public function test_aucune_route_delete_sur_les_actions(): void
    {
        $tiers = Tiers::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $commercial = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $commercial->assignRole('commercial');
        $piste = Piste::factory()->create([
            'filiale_id' => $this->filialeA->getKey(),
            'tiers_id' => $tiers->getKey(),
            'porteur_id' => $commercial->getKey(),
        ]);
        $action = ActionSuivi::factory()->create([
            'filiale_id' => $this->filialeA->getKey(),
            'piste_id' => $piste->getKey(),
            'responsable_id' => $commercial->getKey(),
        ]);

        $reponse = $this->requeteAvec($commercial)->deleteJson('/api/v1/suivi/actions/'.$action->getKey());

        $this->assertContains($reponse->status(), [404, 405]);
    }

    public function test_aucune_route_delete_sur_le_spectre_du_tiers(): void
    {
        $tiers = Tiers::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $commercial = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $commercial->assignRole('commercial');

        $reponse = $this->requeteAvec($commercial)->deleteJson('/api/v1/suivi/tiers/'.$tiers->getKey().'/spectre');

        $this->assertContains($reponse->status(), [404, 405]);
    }

    // -----------------------------------------------------------------
    // Demande directe (hors maquette), ecran 91 « Code » de
    // core_fonction_decisionnelle : le spectre de decision (tiers ET
    // piste) doit rendre fonction_decisionnelle.code, null si non saisi.
    // API-L3 1.4.0 : LigneSpectre.fonction_decisionnelle devient
    // FonctionDecisionnelleResume {id, libelle, code}.
    // -----------------------------------------------------------------

    public function test_le_spectre_du_tiers_rend_le_code_de_la_fonction_decisionnelle(): void
    {
        $tiers = Tiers::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $fonctionCodee = FonctionDecisionnelle::factory()->create([
            'filiale_id' => $this->filialeA->getKey(),
            'libelle' => 'Directeur general',
            'code' => 'DG',
        ]);
        $fonctionNonCodee = FonctionDecisionnelle::factory()->create([
            'filiale_id' => $this->filialeA->getKey(),
            'libelle' => 'Directeur technique',
        ]);

        SpectreDecision::factory()->create([
            'filiale_id' => $this->filialeA->getKey(),
            'tiers_id' => $tiers->getKey(),
            'fonction_decisionnelle_id' => $fonctionCodee->getKey(),
            'contact_id' => null,
            'poids' => 2,
        ]);
        SpectreDecision::factory()->create([
            'filiale_id' => $this->filialeA->getKey(),
            'tiers_id' => $tiers->getKey(),
            'fonction_decisionnelle_id' => $fonctionNonCodee->getKey(),
            'contact_id' => null,
            'poids' => 1,
        ]);

        // dg_filiale (et non commercial) : SpectrePolicy::view accorde ce
        // role sur la seule egalite de filiale (meme patron que les tests
        // RG-08 ci-dessus), sans exiger de detention de compte ni de piste
        // portee — ce que 'commercial' exigerait ici en plus.
        $dgA = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $dgA->assignRole('dg_filiale');

        $reponse = $this->requeteAvec($dgA)->getJson('/api/v1/suivi/tiers/'.$tiers->getKey().'/spectre');

        $reponse->assertOk();
        $lignes = collect((array) $reponse->json('data'))->keyBy(fn (array $ligne): string => (string) $ligne['fonction_decisionnelle']['libelle']);
        $this->assertSame('DG', $lignes->get('Directeur general')['fonction_decisionnelle']['code']);
        $this->assertNull($lignes->get('Directeur technique')['fonction_decisionnelle']['code']);
    }

    public function test_le_spectre_de_la_piste_rend_le_code_de_la_fonction_decisionnelle(): void
    {
        $tiers = Tiers::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $fonctionCodee = FonctionDecisionnelle::factory()->create([
            'filiale_id' => $this->filialeA->getKey(),
            'libelle' => 'Directeur des systemes d\'information',
            'code' => 'DSI',
        ]);

        // ADR-L3-04 : la creation de la piste COPIE le spectre du tiers.
        SpectreDecision::factory()->create([
            'filiale_id' => $this->filialeA->getKey(),
            'tiers_id' => $tiers->getKey(),
            'fonction_decisionnelle_id' => $fonctionCodee->getKey(),
            'contact_id' => null,
            'poids' => 3,
        ]);
        $piste = Piste::factory()->create(['filiale_id' => $this->filialeA->getKey(), 'tiers_id' => $tiers->getKey()]);

        $dgA = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $dgA->assignRole('dg_filiale');

        $reponse = $this->requeteAvec($dgA)->getJson('/api/v1/suivi/pistes/'.$piste->getKey().'/spectre');

        $reponse->assertOk();
        $this->assertCount(1, $reponse->json('data'));
        $reponse->assertJsonPath('data.0.fonction_decisionnelle.code', 'DSI');
    }
}
