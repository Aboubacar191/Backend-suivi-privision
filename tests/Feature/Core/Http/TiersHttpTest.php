<?php

namespace Tests\Feature\Core\Http;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Modules\Core\Models\Contact;
use Modules\Core\Models\Equipe;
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

    /**
     * CA-19, RG-06 — un commercial NON TITULAIRE consulte la fiche (GET
     * /tiers/{id}) d'un tiers de SA PROPRE filiale : 200, pour eviter les
     * doublons (texte de l'ecran Tiers). Seule la MODIFICATION reste
     * reservee au titulaire (voir test_modification_reste_reservee_au_titulaire
     * ci-dessous) : TiersPolicy::view() et ::update() divergent desormais
     * volontairement pour le role 'commercial'.
     */
    public function test_consultation_dun_tiers_de_sa_filiale_reussit_meme_sans_en_etre_titulaire(): void
    {
        $autreCommercial = Utilisateur::factory()->create(['filiale_id' => $this->filiale->getKey()]);
        $autreCommercial->assignRole('commercial');

        $tiers = Tiers::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'titulaire_id' => $autreCommercial->getKey(),
        ]);

        $reponse = $this->withHeader('Authorization', 'Bearer '.$this->jeton($this->commercial))
            ->getJson('/api/v1/tiers/'.$tiers->getKey());

        $reponse->assertOk();
        $reponse->assertJsonPath('id', $tiers->getKey());
    }

    /**
     * CA-19, RG-06 — en revanche, la MODIFICATION (PATCH) d'un tiers de sa
     * propre filiale dont il n'est pas titulaire reste refusee (403) : seule
     * la LECTURE a ete ouverte, pas l'ECRITURE.
     */
    public function test_modification_reste_reservee_au_titulaire(): void
    {
        $autreCommercial = Utilisateur::factory()->create(['filiale_id' => $this->filiale->getKey()]);
        $autreCommercial->assignRole('commercial');

        $tiers = Tiers::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'titulaire_id' => $autreCommercial->getKey(),
        ]);

        $reponse = $this->withHeader('Authorization', 'Bearer '.$this->jeton($this->commercial))
            ->patchJson('/api/v1/tiers/'.$tiers->getKey(), ['ville' => 'Bouake']);

        $reponse->assertStatus(403);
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

        $this->assertDatabaseHas('core_historique_statut_tiers', [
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

    /**
     * Filtre Secteur (activite), egalite exacte — ne remonte que les tiers
     * dont l'activite correspond EXACTEMENT, jamais une correspondance
     * partielle (q reste le seul canal de recherche libre).
     */
    public function test_filtre_activite_est_une_egalite_exacte(): void
    {
        Tiers::factory()->create(['filiale_id' => $this->filiale->getKey(), 'activite' => 'Banque']);
        Tiers::factory()->create(['filiale_id' => $this->filiale->getKey(), 'activite' => 'Banque assurance']);
        Tiers::factory()->create(['filiale_id' => $this->filiale->getKey(), 'activite' => 'Transport']);

        $reponse = $this->withHeader('Authorization', 'Bearer '.$this->jeton($this->commercial))
            ->getJson('/api/v1/tiers?activite=Banque');

        $reponse->assertOk();
        $this->assertCount(1, $reponse->json('data'));
        $reponse->assertJsonPath('data.0.activite', 'Banque');
    }

    /**
     * Filtre Ville, egalite exacte, meme logique que activite.
     */
    public function test_filtre_ville_est_une_egalite_exacte(): void
    {
        Tiers::factory()->create(['filiale_id' => $this->filiale->getKey(), 'ville' => 'Abidjan']);
        Tiers::factory()->create(['filiale_id' => $this->filiale->getKey(), 'ville' => 'Bouake']);

        $reponse = $this->withHeader('Authorization', 'Bearer '.$this->jeton($this->commercial))
            ->getJson('/api/v1/tiers?ville=Bouake');

        $reponse->assertOk();
        $this->assertCount(1, $reponse->json('data'));
        $reponse->assertJsonPath('data.0.ville', 'Bouake');
    }

    /**
     * Une valeur hors perimetre (donc absente de la base pour CETTE
     * filiale) rend une page vide, jamais une erreur : meme comportement
     * documente que titulaire_id.
     */
    public function test_filtre_activite_inconnue_rend_une_page_vide(): void
    {
        Tiers::factory()->create(['filiale_id' => $this->filiale->getKey(), 'activite' => 'Banque']);

        $reponse = $this->withHeader('Authorization', 'Bearer '.$this->jeton($this->commercial))
            ->getJson('/api/v1/tiers?activite=Hotellerie');

        $reponse->assertOk();
        $this->assertSame([], $reponse->json('data'));
    }

    /**
     * GET /tiers/valeurs-filtres — peuple les trois menus (villes,
     * activites, titulaires) a partir du SEUL perimetre visible de
     * l'appelant. Preuve anti-fuite : un tiers et son titulaire d'une AUTRE
     * filiale n'apparaissent JAMAIS, ni par ville, ni par activite, ni par
     * titulaire — alors meme que UtilisateurPolicy::viewAny exclurait ce
     * commercial de GET /utilisateurs (il n'emprunte pas cette route).
     */
    public function test_valeurs_filtres_est_borne_au_perimetre_de_lappelant(): void
    {
        $autreTitulaire = Utilisateur::factory()->create(['filiale_id' => $this->filiale->getKey()]);
        $autreTitulaire->assignRole('commercial');

        Tiers::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'ville' => 'Abidjan',
            'activite' => 'Banque',
            'titulaire_id' => $this->commercial->getKey(),
        ]);
        Tiers::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'ville' => 'Bouake',
            'activite' => 'Transport',
            'titulaire_id' => $autreTitulaire->getKey(),
        ]);

        // Tiers ARCHIVE de la MEME filiale : exclu, comme le comportement
        // par defaut de GET /tiers.
        Tiers::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'ville' => 'Man',
            'activite' => 'Agriculture',
            'statut' => 'archive',
        ]);

        $groupe = Groupe::factory()->create();
        $filialeB = Filiale::factory()->for($groupe)->create();
        $titulaireFilialeB = Utilisateur::factory()->create(['filiale_id' => $filialeB->getKey()]);
        $titulaireFilialeB->assignRole('commercial');

        Tiers::factory()->create([
            'filiale_id' => $filialeB->getKey(),
            'ville' => 'San-Pedro',
            'activite' => 'Mines',
            'titulaire_id' => $titulaireFilialeB->getKey(),
        ]);

        $reponse = $this->withHeader('Authorization', 'Bearer '.$this->jeton($this->commercial))
            ->getJson('/api/v1/tiers/valeurs-filtres');

        $reponse->assertOk();

        $villes = $reponse->json('villes');
        $activites = $reponse->json('activites');
        $titulaireIds = array_column($reponse->json('titulaires'), 'id');

        // Perimetre de la FILIALE de l'appelant : present.
        $this->assertContains('Abidjan', $villes);
        $this->assertContains('Bouake', $villes);
        $this->assertContains('Banque', $activites);
        $this->assertContains('Transport', $activites);
        $this->assertContains($this->commercial->getKey(), $titulaireIds);
        $this->assertContains($autreTitulaire->getKey(), $titulaireIds);

        // Tiers archive de SA PROPRE filiale : absent (coherent avec le
        // comportement par defaut de GET /tiers).
        $this->assertNotContains('Man', $villes);
        $this->assertNotContains('Agriculture', $activites);

        // AUTRE filiale : aucune fuite, ni ville, ni activite, ni titulaire.
        $this->assertNotContains('San-Pedro', $villes);
        $this->assertNotContains('Mines', $activites);
        $this->assertNotContains($titulaireFilialeB->getKey(), $titulaireIds);

        // Liste blanche : un titulaire n'expose que id/nom/prenom, jamais
        // de role ni de perimetre (CLAUDE.md § 4).
        $this->assertEqualsCanonicalizing(
            ['id', 'nom', 'prenom'],
            array_keys($reponse->json('titulaires.0'))
        );
    }

    /**
     * Audit du 2026-12-03 — GET /tiers n'appliquait AUCUN filtre d'equipe
     * pour responsable_commercial, alors que TiersPolicy::view() le
     * restreint a Tiers::releveDeLequipe() (titulaire de SA SEULE equipe) :
     * la liste montrait des tiers d'autres equipes de la meme filiale, dont
     * le clic rendait un 403 masque en message generique cote front.
     */
    public function test_un_responsable_commercial_ne_voit_que_les_tiers_de_son_equipe(): void
    {
        $equipeA = Equipe::factory()->for($this->filiale, 'filiale')->create();
        $equipeB = Equipe::factory()->for($this->filiale, 'filiale')->create();

        $responsable = Utilisateur::factory()->create(['filiale_id' => $this->filiale->getKey(), 'equipe_id' => $equipeA->getKey()]);
        $responsable->assignRole('responsable_commercial');

        $membreEquipeA = Utilisateur::factory()->create(['filiale_id' => $this->filiale->getKey(), 'equipe_id' => $equipeA->getKey()]);
        $membreEquipeB = Utilisateur::factory()->create(['filiale_id' => $this->filiale->getKey(), 'equipe_id' => $equipeB->getKey()]);

        $tiersEquipeA = Tiers::factory()->create(['filiale_id' => $this->filiale->getKey(), 'titulaire_id' => $membreEquipeA->getKey()]);
        $tiersEquipeB = Tiers::factory()->create(['filiale_id' => $this->filiale->getKey(), 'titulaire_id' => $membreEquipeB->getKey()]);

        $reponse = $this->withHeader('Authorization', 'Bearer '.$this->jeton($responsable))
            ->getJson('/api/v1/tiers');

        $reponse->assertOk();
        $ids = array_column($reponse->json('data'), 'id');

        $this->assertContains($tiersEquipeA->getKey(), $ids);
        $this->assertNotContains($tiersEquipeB->getKey(), $ids);
    }

    /**
     * Audit du 2026-12-03 (écran /filiale/comptes/assignation, décision
     * utilisateur explicite) — ?perimetre=filiale lève la restriction
     * d'équipe en LECTURE SEULE : le responsable voit le total et
     * l'affectation de toute sa filiale, pour équilibrer entre équipes.
     */
    public function test_le_parametre_perimetre_filiale_leve_la_restriction_dequipe(): void
    {
        $equipeA = Equipe::factory()->for($this->filiale, 'filiale')->create();
        $equipeB = Equipe::factory()->for($this->filiale, 'filiale')->create();

        $responsable = Utilisateur::factory()->create(['filiale_id' => $this->filiale->getKey(), 'equipe_id' => $equipeA->getKey()]);
        $responsable->assignRole('responsable_commercial');

        $membreEquipeA = Utilisateur::factory()->create(['filiale_id' => $this->filiale->getKey(), 'equipe_id' => $equipeA->getKey()]);
        $membreEquipeB = Utilisateur::factory()->create(['filiale_id' => $this->filiale->getKey(), 'equipe_id' => $equipeB->getKey()]);

        $tiersEquipeA = Tiers::factory()->create(['filiale_id' => $this->filiale->getKey(), 'titulaire_id' => $membreEquipeA->getKey()]);
        $tiersEquipeB = Tiers::factory()->create(['filiale_id' => $this->filiale->getKey(), 'titulaire_id' => $membreEquipeB->getKey()]);

        $reponse = $this->withHeader('Authorization', 'Bearer '.$this->jeton($responsable))
            ->getJson('/api/v1/tiers?perimetre=filiale');

        $reponse->assertOk();
        $ids = array_column($reponse->json('data'), 'id');

        $this->assertContains($tiersEquipeA->getKey(), $ids);
        $this->assertContains($tiersEquipeB->getKey(), $ids);
    }

    /**
     * Cas limite confirme par le test equivalent sur les devis : un
     * responsable_commercial dont equipe_id est NULL (DIRIGE une equipe
     * via core_equipe.responsable_id sans en etre MEMBRE) ne voit aucun
     * tiers — jamais une erreur, jamais une fuite (Tiers::releveDeLequipe(null)
     * vaut toujours false, reproduit fidelement ici).
     */
    public function test_un_responsable_commercial_sans_equipe_id_ne_voit_aucun_tiers(): void
    {
        $responsable = Utilisateur::factory()->create(['filiale_id' => $this->filiale->getKey(), 'equipe_id' => null]);
        $responsable->assignRole('responsable_commercial');

        Tiers::factory()->create(['filiale_id' => $this->filiale->getKey(), 'titulaire_id' => $this->commercial->getKey()]);

        $reponse = $this->withHeader('Authorization', 'Bearer '.$this->jeton($responsable))
            ->getJson('/api/v1/tiers');

        $reponse->assertOk();
        $this->assertSame(0, $reponse->json('meta.total'));
    }

    /**
     * dg_filiale n'est PAS restreint par ce filtre d'equipe (RolesCumules :
     * un octroi plus large ailleurs l'emporte).
     */
    public function test_un_dg_filiale_voit_les_tiers_de_toutes_les_equipes_de_sa_filiale(): void
    {
        $equipeA = Equipe::factory()->for($this->filiale, 'filiale')->create();
        $equipeB = Equipe::factory()->for($this->filiale, 'filiale')->create();

        $dg = Utilisateur::factory()->create(['filiale_id' => $this->filiale->getKey(), 'equipe_id' => null]);
        $dg->assignRole('dg_filiale');

        $membreEquipeA = Utilisateur::factory()->create(['filiale_id' => $this->filiale->getKey(), 'equipe_id' => $equipeA->getKey()]);
        $membreEquipeB = Utilisateur::factory()->create(['filiale_id' => $this->filiale->getKey(), 'equipe_id' => $equipeB->getKey()]);

        $tiersEquipeA = Tiers::factory()->create(['filiale_id' => $this->filiale->getKey(), 'titulaire_id' => $membreEquipeA->getKey()]);
        $tiersEquipeB = Tiers::factory()->create(['filiale_id' => $this->filiale->getKey(), 'titulaire_id' => $membreEquipeB->getKey()]);

        $reponse = $this->withHeader('Authorization', 'Bearer '.$this->jeton($dg))
            ->getJson('/api/v1/tiers');

        $reponse->assertOk();
        $ids = array_column($reponse->json('data'), 'id');

        $this->assertContains($tiersEquipeA->getKey(), $ids);
        $this->assertContains($tiersEquipeB->getKey(), $ids);
    }
}
