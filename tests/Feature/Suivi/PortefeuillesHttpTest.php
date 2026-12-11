<?php

namespace Tests\Feature\Suivi;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Modules\Core\Models\Equipe;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Groupe;
use Modules\Core\Models\ModuleFiliale;
use Modules\Core\Models\PerimetreSupervision;
use Modules\Core\Models\Tiers;
use Modules\Core\Models\Utilisateur;
use Modules\Suivi\Models\AffectationCompte;
use Modules\Suivi\Models\DemandeAttribution;
use Tests\Support\CreeLesRoles;
use Tests\TestCase;

/**
 * Mission BACKEND-L3c1 — couche HTTP des portefeuilles : GET/POST
 * /suivi/affectations, POST /suivi/affectations/{id}/reaffecter,
 * POST /suivi/affectations/{id}/cloturer, GET /suivi/portefeuilles/charge,
 * GET/POST /suivi/demandes-attribution, POST /suivi/demandes-attribution/{id}/decision.
 *
 * RG-27, RG-28, RG-22, ADR-L3-05, ADR-L3-06, ARB-L3-03. Preuves exigees :
 * 404 sur module inactif (jamais 403), cloisonnement par filiale sur les
 * listes, cumul de roles (ajouter un role n'enleve jamais un acces).
 */
class PortefeuillesHttpTest extends TestCase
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
     * pour la duree de vie du garde : sans Auth::forgetGuards() avant
     * chaque appel, un second utilisateur authentifie DANS LE MEME test
     * serait encore vu comme le precedent (convention deja etablie par
     * tests/Feature/Core/Http/TiersHttpTest.php, PerimetreHttpTest.php,
     * OrganisationHttpTest.php).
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

    public function test_module_suivi_inactif_rend_404_jamais_403(): void
    {
        $filiale = Filiale::factory()->for($this->groupe)->create();
        // Aucune ligne core_module_filiale pour cette filiale : vaut inactive.
        $utilisateur = Utilisateur::factory()->create(['filiale_id' => $filiale->getKey()]);
        $utilisateur->assignRole('commercial');

        $reponse = $this->requeteAvec($utilisateur)->getJson('/api/v1/suivi/affectations');

        $reponse->assertStatus(404);
    }

    public function test_module_suivi_explicitement_desactive_rend_404_jamais_403(): void
    {
        $filiale = Filiale::factory()->for($this->groupe)->create();
        ModuleFiliale::query()->create(['filiale_id' => $filiale->getKey(), 'module' => 'suivi', 'actif' => false]);
        $utilisateur = Utilisateur::factory()->create(['filiale_id' => $filiale->getKey()]);
        $utilisateur->assignRole('responsable_commercial');

        $reponse = $this->requeteAvec($utilisateur)->postJson('/api/v1/suivi/demandes-attribution/1/decision', [
            'decision' => 'approuvee',
        ]);

        $reponse->assertStatus(404);
    }

    // -----------------------------------------------------------------
    // Cloisonnement par filiale sur les listes (Global Scope + visiblesPar).
    // -----------------------------------------------------------------

    public function test_cloisonnement_par_filiale_sur_la_liste_des_affectations(): void
    {
        $tiersA = Tiers::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $commercialA = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $commercialA->assignRole('commercial');
        AffectationCompte::factory()->create([
            'filiale_id' => $this->filialeA->getKey(),
            'tiers_id' => $tiersA->getKey(),
            'commercial_id' => $commercialA->getKey(),
        ]);

        $tiersB = Tiers::factory()->create(['filiale_id' => $this->filialeB->getKey()]);
        $commercialB = Utilisateur::factory()->create(['filiale_id' => $this->filialeB->getKey()]);
        $commercialB->assignRole('commercial');
        AffectationCompte::factory()->create([
            'filiale_id' => $this->filialeB->getKey(),
            'tiers_id' => $tiersB->getKey(),
            'commercial_id' => $commercialB->getKey(),
        ]);

        $dgA = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $dgA->assignRole('dg_filiale');

        $reponse = $this->requeteAvec($dgA)->getJson('/api/v1/suivi/affectations');

        $reponse->assertOk();
        $donnees = $reponse->json('data');
        $this->assertCount(1, $donnees);
        $this->assertSame($this->filialeA->getKey(), $donnees[0]['filiale_id']);
        $this->assertSame($commercialA->getKey(), $donnees[0]['commercial']['id']);
    }

    // -----------------------------------------------------------------
    // Cumul de roles : ajouter un role n'enleve jamais un acces
    // (BUG-L1-14, meme scenario que CumulRolesPolicyTest, rejoue en HTTP).
    // -----------------------------------------------------------------

    public function test_cumul_dg_filiale_et_dirigeant_groupe_voit_la_filiale_supervisee(): void
    {
        $admin = Utilisateur::factory()->compteGroupe()->create();
        $admin->assignRole('admin_groupe');

        $tiersB = Tiers::factory()->create(['filiale_id' => $this->filialeB->getKey()]);
        $commercialB = Utilisateur::factory()->create(['filiale_id' => $this->filialeB->getKey()]);
        $commercialB->assignRole('commercial');
        AffectationCompte::factory()->create([
            'filiale_id' => $this->filialeB->getKey(),
            'tiers_id' => $tiersB->getKey(),
            'commercial_id' => $commercialB->getKey(),
        ]);

        // dg_filiale sur A + dirigeant_groupe supervisant B (et seulement B).
        $cumule = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $cumule->assignRole(['dg_filiale', 'dirigeant_groupe']);
        PerimetreSupervision::query()->create([
            'utilisateur_id' => $cumule->getKey(),
            'filiale_id' => $this->filialeB->getKey(),
            'attribue_par' => $admin->getKey(),
            'attribue_at' => now(),
        ]);

        // Sans X-Filiale-Id, contexte.filiale (regle 2) ne retreint PAS le
        // perimetre : il reste filialesAutorisees() au complet, soit [A, B]
        // (dg_filiale verse A, dirigeant_groupe verse B). Le cumul voit donc
        // DEJA B ici — la preuve qui suit isole l'effet du cumul en
        // retrecissant EXPLICITEMENT le contexte a B seul.
        $sansEnTete = $this->requeteAvec($cumule)->getJson('/api/v1/suivi/affectations');
        $sansEnTete->assertOk();
        $this->assertCount(1, $sansEnTete->json('data'));

        // Avec X-Filiale-Id=B, le cumul doit voir B exactement comme un
        // dirigeant_groupe seul le verrait : ajouter dg_filiale(A) n'a pas
        // retreint l'acces a B.
        $avecEnTete = $this->requeteAvec($cumule, $this->filialeB->getKey())->getJson('/api/v1/suivi/affectations');
        $avecEnTete->assertOk();
        $donnees = $avecEnTete->json('data');
        $this->assertCount(1, $donnees);
        $this->assertSame($this->filialeB->getKey(), $donnees[0]['filiale_id']);

        // CONTRASTE : un dg_filiale(A) SEUL (sans dirigeant_groupe) ne voit
        // jamais B — X-Filiale-Id est IGNORE pour un role mono-filiale
        // (CA-16). Ajouter dirigeant_groupe est donc ce qui, seul, a ouvert
        // l'acces a B ci-dessus : un role de plus n'en a retire aucun.
        $dgSeul = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $dgSeul->assignRole('dg_filiale');
        $reponseDgSeul = $this->requeteAvec($dgSeul, $this->filialeB->getKey())->getJson('/api/v1/suivi/affectations');
        $reponseDgSeul->assertOk();
        $this->assertCount(0, $reponseDgSeul->json('data'));
    }

    // -----------------------------------------------------------------
    // Audit du 2026-12-03 (ecran /filiale/comptes/assignation, decision
    // utilisateur explicite) — ?perimetre=filiale leve la restriction
    // d'equipe de responsable_commercial, en LECTURE SEULE.
    // -----------------------------------------------------------------

    public function test_le_parametre_perimetre_filiale_leve_la_restriction_dequipe_sur_les_affectations(): void
    {
        $equipeA = Equipe::factory()->for($this->filialeA, 'filiale')->create();
        $equipeB = Equipe::factory()->for($this->filialeA, 'filiale')->create();

        $responsable = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey(), 'equipe_id' => $equipeA->getKey()]);
        $responsable->assignRole('responsable_commercial');

        $membreEquipeA = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey(), 'equipe_id' => $equipeA->getKey()]);
        $membreEquipeB = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey(), 'equipe_id' => $equipeB->getKey()]);
        $membreEquipeA->assignRole('commercial');
        $membreEquipeB->assignRole('commercial');

        $tiersEquipeA = Tiers::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $tiersEquipeB = Tiers::factory()->create(['filiale_id' => $this->filialeA->getKey()]);

        AffectationCompte::factory()->create([
            'filiale_id' => $this->filialeA->getKey(),
            'tiers_id' => $tiersEquipeA->getKey(),
            'commercial_id' => $membreEquipeA->getKey(),
        ]);
        AffectationCompte::factory()->create([
            'filiale_id' => $this->filialeA->getKey(),
            'tiers_id' => $tiersEquipeB->getKey(),
            'commercial_id' => $membreEquipeB->getKey(),
        ]);

        // Sans le parametre : equipe-borne, l'affectation de l'equipe B est invisible.
        $sansParametre = $this->requeteAvec($responsable)->getJson('/api/v1/suivi/affectations');
        $sansParametre->assertOk();
        $this->assertCount(1, $sansParametre->json('data'));

        // Avec perimetre=filiale : les deux equipes sont visibles.
        $avecParametre = $this->requeteAvec($responsable)->getJson('/api/v1/suivi/affectations?perimetre=filiale');
        $avecParametre->assertOk();
        $this->assertCount(2, $avecParametre->json('data'));
    }

    // -----------------------------------------------------------------
    // RG-28 : objectif et echeance obligatoires a la creation.
    // -----------------------------------------------------------------

    public function test_rg28_objectif_et_echeance_sont_obligatoires_a_la_creation(): void
    {
        $tiers = Tiers::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $commercial = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $commercial->assignRole('commercial');
        $responsable = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $responsable->assignRole('responsable_commercial');

        $reponse = $this->requeteAvec($responsable)->postJson('/api/v1/suivi/affectations', [
            'tiers_id' => [$tiers->getKey()],
            'commercial_id' => $commercial->getKey(),
        ]);

        $reponse->assertStatus(422);
        $reponse->assertJsonMissingPath('code');
        $reponse->assertJsonValidationErrors(['objectif', 'echeance']);
    }

    // -----------------------------------------------------------------
    // RG-27 : un seul titulaire actif par tiers -> 409.
    // -----------------------------------------------------------------

    public function test_rg27_un_second_titulaire_actif_sur_le_meme_tiers_rend_409(): void
    {
        $tiers = Tiers::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $commercial = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $commercial->assignRole('commercial');
        $responsable = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $responsable->assignRole('responsable_commercial');

        $charge = [
            'tiers_id' => [$tiers->getKey()],
            'commercial_id' => $commercial->getKey(),
            'objectif' => 'Reprendre le compte',
            'echeance' => now()->addMonth()->toDateString(),
        ];

        $premiere = $this->requeteAvec($responsable)->postJson('/api/v1/suivi/affectations', $charge);
        $premiere->assertStatus(201);

        $seconde = $this->requeteAvec($responsable)->postJson('/api/v1/suivi/affectations', $charge);
        $seconde->assertStatus(409);
        $seconde->assertJsonPath('code', 'compte_deja_detenu');
    }

    // -----------------------------------------------------------------
    // ARB-L3-06 : dirigeant_groupe est en lecture seule sur les demandes
    // d'attribution — aucune branche dans DemandeAttributionPolicy::decider.
    // -----------------------------------------------------------------

    public function test_dirigeant_groupe_ne_peut_pas_decider_une_demande_dattribution(): void
    {
        $tiers = Tiers::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $demandeur = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $demandeur->assignRole('commercial');
        $demande = DemandeAttribution::factory()->create([
            'filiale_id' => $this->filialeA->getKey(),
            'tiers_id' => $tiers->getKey(),
            'demandeur_id' => $demandeur->getKey(),
        ]);

        $dirigeant = Utilisateur::factory()->compteGroupe()->create();
        $dirigeant->assignRole('dirigeant_groupe');
        PerimetreSupervision::query()->create([
            'utilisateur_id' => $dirigeant->getKey(),
            'filiale_id' => $this->filialeA->getKey(),
            'attribue_par' => $dirigeant->getKey(),
            'attribue_at' => now(),
        ]);

        // Lecture : autorisee (branche dirigeant_groupe de ::view).
        $lecture = $this->requeteAvec($dirigeant, $this->filialeA->getKey())
            ->getJson('/api/v1/suivi/demandes-attribution');
        $lecture->assertOk();

        // Decision : refusee, aucune branche dans ::decider.
        $decision = $this->requeteAvec($dirigeant, $this->filialeA->getKey())
            ->postJson('/api/v1/suivi/demandes-attribution/'.$demande->getKey().'/decision', [
                'decision' => 'approuvee',
            ]);
        $decision->assertStatus(403);
        $decision->assertJsonPath('code', 'RG-06');
    }

    // -----------------------------------------------------------------
    // Mission BACKEND-suivi (ecart maquette 45 « Demandes d'attribution »,
    // sous-ligne « Secteur . Ville » du tiers demande, 12/10/2026) :
    // TiersResume gagne activite/ville, NULLABLES, AJOUT ADDITIF.
    // -----------------------------------------------------------------

    public function test_demande_attribution_expose_activite_et_ville_du_tiers(): void
    {
        $tiers = Tiers::factory()->create([
            'filiale_id' => $this->filialeA->getKey(),
            'activite' => 'Sante',
            'ville' => 'Riviera 3',
        ]);
        $demandeur = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $demandeur->assignRole('commercial');
        DemandeAttribution::factory()->create([
            'filiale_id' => $this->filialeA->getKey(),
            'tiers_id' => $tiers->getKey(),
            'demandeur_id' => $demandeur->getKey(),
        ]);

        // dg_filiale : visiblesPar() s'arrete au Global Scope de filiale,
        // aucune contrainte d'equipe (a la difference de
        // responsable_commercial, qui exige un equipe_id non nul sur le
        // demandeur ET sur lui-meme) — role le plus simple pour isoler ce
        // qui est teste ici (la presence des deux champs), deja le patron
        // de test_cloisonnement_par_filiale_sur_la_liste_des_affectations
        // ci-dessus.
        $dg = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $dg->assignRole('dg_filiale');

        $reponse = $this->requeteAvec($dg)->getJson('/api/v1/suivi/demandes-attribution');

        $reponse->assertOk();
        $this->assertSame('Sante', $reponse->json('data.0.tiers.activite'));
        $this->assertSame('Riviera 3', $reponse->json('data.0.tiers.ville'));
    }

    /**
     * Les deux champs sont NULLABLES : un tiers sans secteur ni ville
     * renseignes ne doit jamais faire 500, juste rendre null.
     */
    public function test_demande_attribution_rend_null_si_le_tiers_na_ni_activite_ni_ville(): void
    {
        $tiers = Tiers::factory()->create([
            'filiale_id' => $this->filialeA->getKey(),
            'activite' => null,
            'ville' => null,
        ]);
        $demandeur = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $demandeur->assignRole('commercial');
        DemandeAttribution::factory()->create([
            'filiale_id' => $this->filialeA->getKey(),
            'tiers_id' => $tiers->getKey(),
            'demandeur_id' => $demandeur->getKey(),
        ]);

        $dg = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $dg->assignRole('dg_filiale');

        $reponse = $this->requeteAvec($dg)->getJson('/api/v1/suivi/demandes-attribution');

        $reponse->assertOk();
        $this->assertNull($reponse->json('data.0.tiers.activite'));
        $this->assertNull($reponse->json('data.0.tiers.ville'));
    }

    // -----------------------------------------------------------------
    // « Un demandeur ne decide jamais de sa propre demande » — verifie par
    // le SERVICE (ADR-L3-06), pas par la Policy.
    // -----------------------------------------------------------------

    public function test_un_demandeur_ne_peut_pas_decider_de_sa_propre_demande(): void
    {
        $tiers = Tiers::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        // dg_filiale : DemandeAttributionPolicy::decider ne compare que la
        // filiale (aucune notion d'equipe), donc la Policy LAISSE PASSER un
        // dg_filiale qui a lui-meme depose la demande — exactement le cas
        // que le SERVICE doit arreter (ADR-L3-06).
        $demandeurResponsable = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $demandeurResponsable->assignRole('dg_filiale');
        $demande = DemandeAttribution::factory()->create([
            'filiale_id' => $this->filialeA->getKey(),
            'tiers_id' => $tiers->getKey(),
            'demandeur_id' => $demandeurResponsable->getKey(),
        ]);

        $reponse = $this->requeteAvec($demandeurResponsable)
            ->postJson('/api/v1/suivi/demandes-attribution/'.$demande->getKey().'/decision', [
                'decision' => 'approuvee',
            ]);

        $reponse->assertStatus(403);
        $reponse->assertJsonPath('code', 'decideur_est_le_demandeur');
    }

    // -----------------------------------------------------------------
    // par_page : defaut 25, plafonne a 100, RAMENE et jamais rejete.
    // -----------------------------------------------------------------

    public function test_par_page_est_plafonne_a_100_et_non_rejete(): void
    {
        $utilisateur = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $utilisateur->assignRole('commercial');

        $reponse = $this->requeteAvec($utilisateur)->getJson('/api/v1/suivi/affectations?par_page=500');

        $reponse->assertOk();
        $reponse->assertJsonPath('meta.par_page', 100);
    }

    // -----------------------------------------------------------------
    // Vue d'encadrement : un commercial ne lit pas la charge de ses pairs.
    // -----------------------------------------------------------------

    public function test_un_commercial_ne_peut_pas_lire_la_charge_de_portefeuille(): void
    {
        $commercial = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $commercial->assignRole('commercial');

        $reponse = $this->requeteAvec($commercial)->getJson('/api/v1/suivi/portefeuilles/charge');

        $reponse->assertStatus(403);
    }

    public function test_charge_de_portefeuille_rend_une_ligne_a_zero_pour_un_commercial_sans_portefeuille(): void
    {
        $responsable = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $responsable->assignRole('responsable_commercial');
        $equipe = Equipe::factory()->for($this->filialeA, 'filiale')->create(['responsable_id' => $responsable->getKey()]);
        $responsable->update(['equipe_id' => $equipe->getKey()]);

        $commercialSansPortefeuille = Utilisateur::factory()->create([
            'filiale_id' => $this->filialeA->getKey(),
            'equipe_id' => $equipe->getKey(),
        ]);
        $commercialSansPortefeuille->assignRole('commercial');

        $reponse = $this->requeteAvec($responsable)->getJson('/api/v1/suivi/portefeuilles/charge');

        $reponse->assertOk();
        /** @var array<int, array<string, mixed>> $donnees */
        $donnees = $reponse->json('data');
        $ligne = collect($donnees)->firstWhere('commercial.id', $commercialSansPortefeuille->getKey());
        $this->assertNotNull($ligne, 'Un commercial sans portefeuille doit apparaitre avec une ligne a zero.');
        $this->assertSame(0, $ligne['comptes_actifs']);
        $this->assertSame(0, $ligne['montant_potentiel_total']);
    }

    // -----------------------------------------------------------------
    // Mission BACKEND-suivi (ecart maquette 42 second tableau « Comptes
    // non travailles », 12/10/2026) — GET /suivi/portefeuilles/
    // comptes-non-travailles. MEME POLICY, MEME PERIMETRE que GET
    // /suivi/portefeuilles/charge (vue d'ENCADREMENT, voir les deux tests
    // juste au-dessus).
    // -----------------------------------------------------------------

    public function test_un_commercial_ne_peut_pas_lire_la_liste_des_comptes_non_travailles(): void
    {
        $commercial = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $commercial->assignRole('commercial');

        $reponse = $this->requeteAvec($commercial)->getJson('/api/v1/suivi/portefeuilles/comptes-non-travailles');

        $reponse->assertStatus(403);
    }

    public function test_comptes_non_travailles_rend_une_liste_nommee_triee_par_affecte_depuis_le(): void
    {
        $responsable = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $responsable->assignRole('responsable_commercial');
        $equipe = Equipe::factory()->for($this->filialeA, 'filiale')->create(['responsable_id' => $responsable->getKey()]);
        $responsable->update(['equipe_id' => $equipe->getKey()]);

        $commercial = Utilisateur::factory()->create([
            'filiale_id' => $this->filialeA->getKey(),
            'equipe_id' => $equipe->getKey(),
            'nom' => 'Traore',
            'prenom' => 'Issa',
        ]);
        $commercial->assignRole('commercial');

        // La plus ANCIENNE (60 jours) doit sortir EN PREMIER.
        $tiersAncien = Tiers::factory()->create(['filiale_id' => $this->filialeA->getKey(), 'raison_sociale' => 'Ancien Client SARL']);
        $affectationAncienne = AffectationCompte::factory()->create([
            'filiale_id' => $this->filialeA->getKey(),
            'tiers_id' => $tiersAncien->getKey(),
            'commercial_id' => $commercial->getKey(),
            'statut' => 'affectee',
        ]);
        $affectationAncienne->forceFill(['created_at' => now()->subDays(60)])->save();

        $tiersRecent = Tiers::factory()->create(['filiale_id' => $this->filialeA->getKey(), 'raison_sociale' => 'Recent Client SARL']);
        $affectationRecente = AffectationCompte::factory()->create([
            'filiale_id' => $this->filialeA->getKey(),
            'tiers_id' => $tiersRecent->getKey(),
            'commercial_id' => $commercial->getKey(),
            'statut' => 'affectee',
        ]);
        $affectationRecente->forceFill(['created_at' => now()->subDays(20)])->save();

        $reponse = $this->requeteAvec($responsable)->getJson('/api/v1/suivi/portefeuilles/comptes-non-travailles');

        $reponse->assertOk();
        $donnees = $reponse->json('data');
        $this->assertCount(2, $donnees);
        $this->assertSame($affectationAncienne->getKey(), $donnees[0]['affectation_id']);
        $this->assertSame('Ancien Client SARL', $donnees[0]['tiers']['raison_sociale']);
        $this->assertSame($commercial->getKey(), $donnees[0]['titulaire']['id']);
        $this->assertSame('Traore', $donnees[0]['titulaire']['nom']);
        $this->assertGreaterThanOrEqual(60, $donnees[0]['jours_sans_activite']);
        $this->assertSame($affectationRecente->getKey(), $donnees[1]['affectation_id']);
        $reponse->assertJsonStructure(['meta' => ['page', 'par_page', 'total', 'total_pages']]);
    }

    public function test_comptes_non_travailles_respecte_le_cloisonnement_par_filiale(): void
    {
        $dgA = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $dgA->assignRole('dg_filiale');

        $commercialA = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $commercialA->assignRole('commercial');
        $tiersA = Tiers::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        AffectationCompte::factory()->create([
            'filiale_id' => $this->filialeA->getKey(),
            'tiers_id' => $tiersA->getKey(),
            'commercial_id' => $commercialA->getKey(),
            'statut' => 'affectee',
        ]);

        $commercialB = Utilisateur::factory()->create(['filiale_id' => $this->filialeB->getKey()]);
        $commercialB->assignRole('commercial');
        $tiersB = Tiers::factory()->create(['filiale_id' => $this->filialeB->getKey()]);
        AffectationCompte::factory()->create([
            'filiale_id' => $this->filialeB->getKey(),
            'tiers_id' => $tiersB->getKey(),
            'commercial_id' => $commercialB->getKey(),
            'statut' => 'affectee',
        ]);

        $reponse = $this->requeteAvec($dgA)->getJson('/api/v1/suivi/portefeuilles/comptes-non-travailles');

        $reponse->assertOk();
        $donnees = $reponse->json('data');
        $this->assertCount(1, $donnees);
        $this->assertSame($commercialA->getKey(), $donnees[0]['titulaire']['id']);
    }

    // -----------------------------------------------------------------
    // ADR-L3-05 : aucune route DELETE (RG-22).
    // -----------------------------------------------------------------

    public function test_aucune_route_delete_sur_les_affectations(): void
    {
        $tiers = Tiers::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $commercial = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $commercial->assignRole('commercial');
        $affectation = AffectationCompte::factory()->create([
            'filiale_id' => $this->filialeA->getKey(),
            'tiers_id' => $tiers->getKey(),
            'commercial_id' => $commercial->getKey(),
        ]);

        $reponse = $this->requeteAvec($commercial)
            ->deleteJson('/api/v1/suivi/affectations/'.$affectation->getKey());

        $this->assertContains($reponse->status(), [404, 405]);
    }
}
