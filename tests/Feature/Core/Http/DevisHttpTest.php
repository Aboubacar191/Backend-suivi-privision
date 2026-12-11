<?php

namespace Tests\Feature\Core\Http;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Modules\Core\Events\DevisAccepte;
use Modules\Core\Events\DevisEmis;
use Modules\Core\Http\Resources\DevisResource;
use Modules\Core\Models\AffectationPiste;
use Modules\Core\Models\Contact;
use Modules\Core\Models\Devis;
use Modules\Core\Models\Equipe;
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

    // -----------------------------------------------------------------
    // Ajout du 07/10/2026 (ecran 22 « Synthese » de la fiche tiers) :
    // GET /devis?tiers_id rend l'UNION des devis de TOUTES les pistes du
    // tiers, independamment de piste_id.
    // -----------------------------------------------------------------

    public function test_filtre_tiers_id_rend_les_devis_de_toutes_les_pistes_du_tiers(): void
    {
        $tiersId = $this->piste->tiers_id;

        $autrePiste = Piste::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'tiers_id' => $tiersId,
            'porteur_id' => $this->commercial->getKey(),
        ]);

        $devisPisteUne = Devis::factory()->create(['filiale_id' => $this->filiale->getKey(), 'piste_id' => $this->piste->getKey()]);
        $devisPisteDeux = Devis::factory()->create(['filiale_id' => $this->filiale->getKey(), 'piste_id' => $autrePiste->getKey()]);

        // Devis d'une AUTRE piste, d'un AUTRE tiers : ne doit jamais
        // apparaitre dans l'union.
        $autreTiers = Tiers::factory()->create(['filiale_id' => $this->filiale->getKey()]);
        $pisteHorsTiers = Piste::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'tiers_id' => $autreTiers->getKey(),
            'porteur_id' => $this->commercial->getKey(),
        ]);
        Devis::factory()->create(['filiale_id' => $this->filiale->getKey(), 'piste_id' => $pisteHorsTiers->getKey()]);

        $reponse = $this->withHeader('Authorization', 'Bearer '.$this->jeton($this->commercial))
            ->getJson('/api/v1/devis?tiers_id='.$tiersId);

        $reponse->assertOk();
        $ids = array_column($reponse->json('data'), 'id');
        $this->assertCount(2, $ids);
        $this->assertContains($devisPisteUne->getKey(), $ids);
        $this->assertContains($devisPisteDeux->getKey(), $ids);
    }

    public function test_filtre_piste_id_et_tiers_id_sont_independants_et_combinables(): void
    {
        $tiersId = $this->piste->tiers_id;

        $autrePiste = Piste::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'tiers_id' => $tiersId,
            'porteur_id' => $this->commercial->getKey(),
        ]);

        $devisPisteUne = Devis::factory()->create(['filiale_id' => $this->filiale->getKey(), 'piste_id' => $this->piste->getKey()]);
        Devis::factory()->create(['filiale_id' => $this->filiale->getKey(), 'piste_id' => $autrePiste->getKey()]);

        // piste_id ET tiers_id combines : restreint a l'INTERSECTION,
        // c'est-a-dire aux devis de cette piste precise (qui appartient
        // bien a ce tiers).
        $reponse = $this->withHeader('Authorization', 'Bearer '.$this->jeton($this->commercial))
            ->getJson('/api/v1/devis?piste_id='.$this->piste->getKey().'&tiers_id='.$tiersId);

        $reponse->assertOk();
        $ids = array_column($reponse->json('data'), 'id');
        $this->assertSame([$devisPisteUne->getKey()], $ids);
    }

    public function test_filtre_tiers_id_hors_perimetre_rend_une_page_vide_jamais_une_erreur(): void
    {
        $autreGroupe = Groupe::factory()->create();
        $autreFiliale = Filiale::factory()->for($autreGroupe)->create();
        $tiersAilleurs = Tiers::factory()->create(['filiale_id' => $autreFiliale->getKey()]);
        $pisteAilleurs = Piste::factory()->create([
            'filiale_id' => $autreFiliale->getKey(),
            'tiers_id' => $tiersAilleurs->getKey(),
        ]);
        Devis::factory()->create(['filiale_id' => $autreFiliale->getKey(), 'piste_id' => $pisteAilleurs->getKey()]);

        $reponse = $this->withHeader('Authorization', 'Bearer '.$this->jeton($this->commercial))
            ->getJson('/api/v1/devis?tiers_id='.$tiersAilleurs->getKey());

        // Le Global Scope de filiale (nature Commerciale) rend la piste de
        // l'autre filiale INVISIBLE a la sous-requete : la liste des
        // piste_id correspondants est vide, donc whereIn ne retient aucun
        // devis — page vide, jamais une erreur ni une fuite inter-filiale.
        $reponse->assertOk();
        $this->assertSame([], $reponse->json('data'));
    }

    // -----------------------------------------------------------------
    // Ajout du 08/10/2026 (ecran Devis, liste globale, ecran 80) : piste
    // (PisteResume) et commercial (UtilisateurResume|null), DERIVES de la
    // piste deja rattachee, sans N+1 et sans fuite hors perimetre.
    // -----------------------------------------------------------------

    public function test_le_devis_rend_la_piste_et_le_commercial_portes_par_la_piste(): void
    {
        $tiers = Tiers::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'raison_sociale' => 'Societe Alpha',
        ]);
        $commercial = Utilisateur::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'nom' => 'Kone',
            'prenom' => 'Awa',
        ]);
        $commercial->assignRole('commercial');
        $piste = Piste::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'tiers_id' => $tiers->getKey(),
            'porteur_id' => $commercial->getKey(),
            'intitule' => 'Deploiement CRM',
            'statut' => 'en_cours',
        ]);
        $devis = Devis::factory()->create(['filiale_id' => $this->filiale->getKey(), 'piste_id' => $piste->getKey()]);

        // Vue par un dg_filiale (visibilite independante du porteur, RG-02)
        // pour isoler la preuve de contenu de toute question d'autorisation.
        $dgFiliale = Utilisateur::factory()->create(['filiale_id' => $this->filiale->getKey()]);
        $dgFiliale->assignRole('dg_filiale');

        $reponse = $this->withHeader('Authorization', 'Bearer '.$this->jeton($dgFiliale))
            ->getJson('/api/v1/devis/'.$devis->getKey());

        $reponse->assertOk();
        $reponse->assertJsonPath('piste.id', $piste->getKey());
        $reponse->assertJsonPath('piste.intitule', 'Deploiement CRM');
        $reponse->assertJsonPath('piste.statut', 'en_cours');
        $reponse->assertJsonPath('piste.tiers.id', $tiers->getKey());
        $reponse->assertJsonPath('piste.tiers.raison_sociale', 'Societe Alpha');
        $reponse->assertJsonPath('commercial.id', $commercial->getKey());
        $reponse->assertJsonPath('commercial.nom', 'Kone');
        $reponse->assertJsonPath('commercial.prenom', 'Awa');

        // LISTE BLANCHE (CLAUDE.md § 4) : aucun champ hors perimetre (ni de
        // pilotage, ni de suivi, ni interne a la filiale) ne doit fuiter via
        // ces deux nouvelles projections.
        $corps = $reponse->json();
        $this->assertSame(['id', 'intitule', 'statut', 'tiers'], array_keys($corps['piste']));
        $this->assertSame(['id', 'raison_sociale', 'code_client', 'rccm', 'statut', 'activite', 'ville'], array_keys($corps['piste']['tiers']));
        $this->assertSame(['id', 'nom', 'prenom'], array_keys($corps['commercial']));
    }

    public function test_le_devis_rend_commercial_a_null_quand_la_piste_na_aucun_porteur_actif(): void
    {
        // Cas limite explicitement NULLABLE PAR PRUDENCE : RG-02 et la cle
        // etrangere de core_piste.porteur_id interdisent de provoquer ce
        // cas par la base (porteur_id est NOT NULL et contraint). Le DTO ne
        // doit neanmoins pas produire une erreur 500 de serialisation si la
        // relation ne resout un jour aucun utilisateur : simule directement
        // sur des instances en memoire (aucune ecriture en base), sans
        // passer par l'eager-load du controleur.
        $tiers = $this->piste->tiers;

        $piste = Piste::factory()->make([
            'id' => 999001,
            'filiale_id' => $this->filiale->getKey(),
            'tiers_id' => $tiers->getKey(),
        ]);
        $piste->setRelation('tiers', $tiers);
        $piste->setRelation('porteur', null);

        $devis = Devis::factory()->make([
            'id' => 999002,
            'filiale_id' => $this->filiale->getKey(),
            'piste_id' => $piste->getKey(),
        ]);
        $devis->setRelation('piste', $piste);
        $devis->setRelation('contactDestinataire', null);

        $corps = (new DevisResource($devis))->response()->getData(true);

        $this->assertNull($corps['commercial']);
        $this->assertSame($piste->getKey(), $corps['piste']['id']);
        $this->assertSame($tiers->getKey(), $corps['piste']['tiers']['id']);
    }

    public function test_liste_devis_de_pistes_differentes_ne_genere_pas_de_n_plus_1(): void
    {
        $dgFiliale = Utilisateur::factory()->create(['filiale_id' => $this->filiale->getKey()]);
        $dgFiliale->assignRole('dg_filiale');

        Devis::factory()->create(['filiale_id' => $this->filiale->getKey(), 'piste_id' => $this->piste->getKey()]);

        // Appel de chauffe, HORS mesure (meme convention que
        // ResolutionPerimetreRequeteCountTest::compterRequetesPourPage) :
        // le tout premier appel authentifie du test paie la resolution du
        // token Sanctum ET le chargement en cache du registre de roles/
        // permissions de Spatie (requetes qui ne se reproduisent plus
        // ensuite, memoisees pour la duree du conteneur de test). Sans cette
        // chauffe, la PREMIERE mesure porterait ce cout ponctuel et la
        // comparaison ne prouverait rien sur le N+1 cherche.
        $this->compterRequetesListeDevis($dgFiliale);

        $requetesUnDevis = $this->compterRequetesListeDevis($dgFiliale);

        // Cinq devis supplementaires, CHACUN sur une piste distincte, un
        // tiers distinct et un commercial (porteur) distinct : le pire cas
        // pour un N+1 (aucune ligne ne partage sa piste, son tiers ou son
        // commercial avec une autre).
        for ($i = 0; $i < 5; $i++) {
            $tiers = Tiers::factory()->create(['filiale_id' => $this->filiale->getKey()]);
            $commercial = Utilisateur::factory()->create(['filiale_id' => $this->filiale->getKey()]);
            $commercial->assignRole('commercial');
            $piste = Piste::factory()->create([
                'filiale_id' => $this->filiale->getKey(),
                'tiers_id' => $tiers->getKey(),
                'porteur_id' => $commercial->getKey(),
            ]);
            Devis::factory()->create(['filiale_id' => $this->filiale->getKey(), 'piste_id' => $piste->getKey()]);
        }

        $requetesSixDevis = $this->compterRequetesListeDevis($dgFiliale);

        $this->assertSame(
            $requetesUnDevis,
            $requetesSixDevis,
            'Le nombre de requetes SQL de GET /devis ne doit pas varier avec le nombre de pistes, de tiers ou de commerciaux distincts portes par la page (anti-N+1, piste.tiers et piste.porteur eager-charges en groupe).'
        );
    }

    private function compterRequetesListeDevis(Utilisateur $utilisateur): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();

        $this->withHeader('Authorization', 'Bearer '.$this->jeton($utilisateur))
            ->getJson('/api/v1/devis')
            ->assertOk();

        $nombre = count(DB::getQueryLog());

        DB::disableQueryLog();

        return $nombre;
    }

    // -----------------------------------------------------------------
    // BUG DE SECURITE CORRIGE (meme classe que celui deja corrige sur
    // GET /activites, Modules\Core\Models\Activite::visiblesPar()) :
    // GET /devis n'appliquait aucune restriction au-dela du Global Scope
    // de filiale. Modules\Core\Models\Devis::visiblesPar().
    // -----------------------------------------------------------------

    public function test_un_commercial_sans_filtre_ne_voit_que_les_devis_de_ses_propres_pistes(): void
    {
        $collegue = Utilisateur::factory()->create(['filiale_id' => $this->filiale->getKey()]);
        $collegue->assignRole('commercial');

        $pisteOuJeSuisPorteur = $this->piste;

        $pisteOuJeSuisCoCommercial = Piste::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'tiers_id' => $this->piste->tiers_id,
            'porteur_id' => $collegue->getKey(),
        ]);
        AffectationPiste::factory()->coCommercial()->create([
            'filiale_id' => $this->filiale->getKey(),
            'piste_id' => $pisteOuJeSuisCoCommercial->getKey(),
            'utilisateur_id' => $this->commercial->getKey(),
        ]);

        $pisteDuCollegueSeul = Piste::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'tiers_id' => $this->piste->tiers_id,
            'porteur_id' => $collegue->getKey(),
        ]);

        $devisSurMaPisteDontJeSuisPorteur = Devis::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'piste_id' => $pisteOuJeSuisPorteur->getKey(),
        ]);

        $devisSurPisteOuJeSuisCoCommercial = Devis::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'piste_id' => $pisteOuJeSuisCoCommercial->getKey(),
        ]);

        $devisHorsPerimetre = Devis::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'piste_id' => $pisteDuCollegueSeul->getKey(),
        ]);

        $reponse = $this->withHeader('Authorization', 'Bearer '.$this->jeton($this->commercial))
            ->getJson('/api/v1/devis');

        $reponse->assertOk();
        $ids = array_column($reponse->json('data'), 'id');

        $this->assertContains($devisSurMaPisteDontJeSuisPorteur->getKey(), $ids);
        $this->assertContains($devisSurPisteOuJeSuisCoCommercial->getKey(), $ids);
        $this->assertNotContains($devisHorsPerimetre->getKey(), $ids, 'Fuite entre collegues de la meme filiale : non corrigee.');
        $this->assertSame(2, $reponse->json('meta.total'));
    }

    public function test_un_responsable_commercial_sans_filtre_ne_voit_que_les_devis_de_son_equipe(): void
    {
        $equipeA = Equipe::factory()->for($this->filiale, 'filiale')->create();
        $equipeB = Equipe::factory()->for($this->filiale, 'filiale')->create();

        // Le responsable DIRIGE equipeA (core_equipe.responsable_id) : il n'est
        // PAS necessairement lui-meme membre de sa propre equipe (equipe_id
        // reste NULL ici expres) — c'est l'etat le plus courant en donnee
        // reelle, et celui que BUG audit-UX F-05/F-06 ne couvrait pas.
        $responsable = Utilisateur::factory()->create(['filiale_id' => $this->filiale->getKey(), 'equipe_id' => null]);
        $responsable->assignRole('responsable_commercial');
        $equipeA->update(['responsable_id' => $responsable->getKey()]);

        $membreEquipeA = Utilisateur::factory()->create(['filiale_id' => $this->filiale->getKey(), 'equipe_id' => $equipeA->getKey()]);
        $membreEquipeB = Utilisateur::factory()->create(['filiale_id' => $this->filiale->getKey(), 'equipe_id' => $equipeB->getKey()]);

        $pisteDeLequipeA = Piste::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'tiers_id' => $this->piste->tiers_id,
            'porteur_id' => $membreEquipeA->getKey(),
        ]);

        $pisteDeLequipeB = Piste::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'tiers_id' => $this->piste->tiers_id,
            'porteur_id' => $membreEquipeB->getKey(),
        ]);

        $devisDeLequipeA = Devis::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'piste_id' => $pisteDeLequipeA->getKey(),
        ]);

        $devisDeLequipeB = Devis::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'piste_id' => $pisteDeLequipeB->getKey(),
        ]);

        $reponse = $this->withHeader('Authorization', 'Bearer '.$this->jeton($responsable))
            ->getJson('/api/v1/devis');

        $reponse->assertOk();
        $ids = array_column($reponse->json('data'), 'id');

        $this->assertContains($devisDeLequipeA->getKey(), $ids);
        $this->assertNotContains($devisDeLequipeB->getKey(), $ids, 'Fuite vers une autre equipe de la meme filiale : non corrigee.');
        $this->assertSame(1, $reponse->json('meta.total'));
    }

    /**
     * Audit du 2026-12-03 (bascule Mode Commercial/Manager, ecran Offres) —
     * porteur_id est une RESTRICTION SUPPLEMENTAIRE (ET logique) sur
     * l'ensemble deja borne par Devis::visiblesPar() : le responsable voit
     * TOUTE son equipe par defaut (test ci-dessus), ?porteur_id=<lui-meme>
     * doit le restreindre a SES PROPRES devis, meme s'il en porte lui-meme
     * (un manager peut aussi etre porteur d'une piste).
     */
    public function test_filtre_porteur_id_restreint_le_responsable_commercial_a_ses_propres_devis(): void
    {
        $equipeA = Equipe::factory()->for($this->filiale, 'filiale')->create();

        // ICI, contrairement au test d'equipe ci-dessus, le responsable EST
        // membre de sa propre equipe (equipe_id renseigne) : c'est la seule
        // facon, avec le modele de visibilite actuel (Devis::visiblesPar(),
        // jointure via core_affectation_piste.utilisateur.equipe_id), qu'un
        // manager porteur d'une piste voie son propre devis — un
        // responsable_commercial sans la jointure equipe ne verrait JAMAIS
        // ses propres pistes, meme porteur_id correctement filtre.
        $responsable = Utilisateur::factory()->create(['filiale_id' => $this->filiale->getKey(), 'equipe_id' => $equipeA->getKey()]);
        $responsable->assignRole('responsable_commercial');
        $equipeA->update(['responsable_id' => $responsable->getKey()]);

        $membreEquipeA = Utilisateur::factory()->create(['filiale_id' => $this->filiale->getKey(), 'equipe_id' => $equipeA->getKey()]);

        $pisteDuMembre = Piste::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'tiers_id' => $this->piste->tiers_id,
            'porteur_id' => $membreEquipeA->getKey(),
        ]);

        $pisteDuResponsable = Piste::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'tiers_id' => $this->piste->tiers_id,
            'porteur_id' => $responsable->getKey(),
        ]);

        $devisDuMembre = Devis::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'piste_id' => $pisteDuMembre->getKey(),
        ]);

        $devisDuResponsable = Devis::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'piste_id' => $pisteDuResponsable->getKey(),
        ]);

        $reponse = $this->withHeader('Authorization', 'Bearer '.$this->jeton($responsable))
            ->getJson('/api/v1/devis?porteur_id='.$responsable->getKey());

        $reponse->assertOk();
        $ids = array_column($reponse->json('data'), 'id');

        $this->assertContains($devisDuResponsable->getKey(), $ids);
        $this->assertNotContains($devisDuMembre->getKey(), $ids);
        $this->assertSame(1, $reponse->json('meta.total'));
    }

    public function test_un_admin_groupe_sans_filtre_ne_voit_aucun_devis(): void
    {
        $admin = Utilisateur::factory()->compteGroupe()->create();
        $admin->assignRole('admin_groupe');

        Devis::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'piste_id' => $this->piste->getKey(),
        ]);

        $reponse = $this->withHeader('Authorization', 'Bearer '.$this->jeton($admin))
            ->getJson('/api/v1/devis');

        $reponse->assertOk();
        $this->assertSame([], $reponse->json('data'));
        $this->assertSame(0, $reponse->json('meta.total'));
    }
}
