<?php

namespace Tests\Feature\Suivi;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Modules\Core\Models\Activite;
use Modules\Core\Models\Devis;
use Modules\Core\Models\Equipe;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Groupe;
use Modules\Core\Models\ModuleFiliale;
use Modules\Core\Models\Piste;
use Modules\Core\Models\Tiers;
use Modules\Core\Models\TypeActivite;
use Modules\Core\Models\Utilisateur;
use Modules\Suivi\Models\ActionSuivi;
use Modules\Suivi\Models\AffectationCompte;
use Tests\Support\CreeLesRoles;
use Tests\TestCase;

/**
 * API-L7 operationId=ficheCommercialeSuivi — GET /suivi/tableaux-de-bord/
 * commercial/fiche (mission BI commercial, 14/10/2026, decision utilisateur
 * explicite — capture d'ecran precise a reproduire). MEME STRUCTURE QUE
 * Tests\Feature\Suivi\FrequenceActivitesCommercialHttpTest/
 * TableauxDeBordSuiviHttpTest (meme middleware, meme Policy voirCommercial).
 *
 * LE JOUR DE REFERENCE EST FIGE AU MERCREDI DE LA SEMAINE COURANTE : la
 * semaine ISO 8601 et les fenetres de 30 jours sont definies par rapport a
 * ce jour, et un test lance un lundi ou un dimanche mesurerait une fenetre
 * differente sans le dire.
 */
class FicheCommercialeSuiviHttpTest extends TestCase
{
    use CreeLesRoles;
    use RefreshDatabase;

    private Groupe $groupe;

    private Filiale $filialeA;

    protected function setUp(): void
    {
        parent::setUp();

        $this->creeLesRoles();

        $this->travelTo(Carbon::now()->startOfWeek(Carbon::MONDAY)->addDays(2)->setTime(10, 0));

        $this->groupe = Groupe::factory()->create();
        $this->filialeA = Filiale::factory()->for($this->groupe)->create();

        ModuleFiliale::query()->create(['filiale_id' => $this->filialeA->getKey(), 'module' => 'suivi', 'actif' => true]);
    }

    private function requeteAvec(Utilisateur $utilisateur): static
    {
        // MEME DISCIPLINE QUE TableauxDeBordSuiviHttpTest::requeteAvec() :
        // plusieurs tests de ce fichier authentifient successivement DEUX
        // commerciaux DIFFERENTS DANS LA MEME METHODE DE TEST (ex. seuils de
        // tendance) — SANS CE RESET, le guard 'sanctum' reste memorise sur
        // le PREMIER utilisateur authentifie et chaque requete suivante
        // recalculerait la fiche du mauvais commercial.
        Auth::forgetGuards();

        return $this->withHeader('Authorization', 'Bearer '.$utilisateur->createToken('api')->plainTextToken);
    }

    private function utilisateur(Filiale $filiale, string $role, ?Equipe $equipe = null): Utilisateur
    {
        $utilisateur = Utilisateur::factory()->for($filiale, 'filiale')->create([
            'equipe_id' => $equipe?->getKey(),
        ]);
        $utilisateur->assignRole($role);

        return $utilisateur;
    }

    public function test_commercial_consulte_sa_propre_fiche_rend_la_forme_publiee_et_les_grandeurs_attendues(): void
    {
        $equipe = Equipe::factory()->for($this->filialeA, 'filiale')->create();
        $responsable = $this->utilisateur($this->filialeA, 'responsable_commercial', $equipe);
        $alice = $this->utilisateur($this->filialeA, 'commercial', $equipe);
        $tiers = Tiers::factory()->for($this->filialeA, 'filiale')->create();
        $type = TypeActivite::factory()->for($this->filialeA, 'filiale')->create(['compte_rdv' => false]);
        $typeRdv = TypeActivite::factory()->for($this->filialeA, 'filiale')->create(['compte_rdv' => true]);

        // Portefeuille : un compte actif (comptes_actifs) et une action en
        // retard (kpis.actions_en_retard) — MEME INVOCATION de
        // ChargePortefeuille::pourCommerciaux(), ARB-L7-11.
        AffectationCompte::factory()->for($this->filialeA, 'filiale')->create(['commercial_id' => $alice->getKey()]);

        $piste = Piste::factory()->for($this->filialeA, 'filiale')->for($tiers, 'tiers')->for($alice, 'porteur')->create(['statut' => 'en_cours']);
        Piste::factory()->for($this->filialeA, 'filiale')->for($tiers, 'tiers')->for($alice, 'porteur')->create(['statut' => 'gagnee']);

        ActionSuivi::factory()->for($this->filialeA, 'filiale')->for($piste, 'piste')->create([
            'responsable_id' => $alice->getKey(), 'statut' => 'a_faire', 'echeance' => now()->subDay()->toDateString(),
        ]);

        // Activites de la semaine courante (rattachees a une piste).
        Activite::factory()->for($this->filialeA, 'filiale')->for($type, 'typeActivite')->for($piste, 'piste')->for($tiers, 'tiers')->create([
            'auteur_id' => $alice->getKey(), 'date_heure' => now(), 'objet' => 'Appel de suivi',
        ]);
        // Une visite (compte_rdv = true), sans piste (prospection amont).
        Activite::factory()->for($this->filialeA, 'filiale')->for($typeRdv, 'typeActivite')->for($tiers, 'tiers')->create([
            'auteur_id' => $alice->getKey(), 'date_heure' => now(), 'piste_id' => null, 'objet' => 'Visite terrain',
        ]);

        // Devis EMIS dans la fenetre des 30 jours courants.
        Devis::factory()->for($this->filialeA, 'filiale')->for($piste, 'piste')->emis()->create(['total_ht' => 2_000_000]);
        // Devis EMIS et ACCEPTE il y a 10 jours : contribue a devis_emis_30j
        // ET au mois civil courant de transformation_6_mois.
        Devis::factory()->for($this->filialeA, 'filiale')->for($piste, 'piste')->create([
            'statut' => 'accepte', 'total_ht' => 1_000_000,
            'date_emission' => now()->subDays(10)->toDateString(),
            'date_acceptation' => now()->subDays(5)->toDateString(),
        ]);
        // Devis EMIS il y a 45 jours : fenetre PRECEDENTE des 30 jours.
        Devis::factory()->for($this->filialeA, 'filiale')->for($piste, 'piste')->create([
            'statut' => 'emis', 'total_ht' => 500_000, 'date_emission' => now()->subDays(45)->toDateString(),
        ]);

        $reponse = $this->requeteAvec($alice)->getJson('/api/v1/suivi/tableaux-de-bord/commercial/fiche');

        $reponse->assertOk();

        $this->assertSame(
            ['commercial', 'equipe', 'filiale', 'responsable', 'comptes_actifs', 'pistes_actives', 'devis_emis', 'regularite_semaines', 'tendance', 'frequence_hebdomadaire', 'kpis', 'evolution_30_jours', 'transformation_6_mois', 'devis_emis_par_mois', 'dernieres_activites', 'pistes_en_cours'],
            array_keys($reponse->json())
        );

        // D1 (audit du 2026-12-06) — champ racine 'devis_emis', fenetre
        // explicite absente -> MEME valeur que kpis.devis_emis_30j.periode_
        // courante (30j glissants, compatibilite), MEME forme que equipe()/
        // classementCommerciaux() (voir DevisEmisReconciliationTest).
        $reponse->assertJsonPath('devis_emis.montant_total_ht', 3_000_000);
        $reponse->assertJsonPath('devis_emis.nombre', 2);

        $reponse->assertJsonPath('commercial.id', $alice->getKey());
        $reponse->assertJsonPath('equipe.id', $equipe->getKey());
        $reponse->assertJsonPath('responsable.id', $responsable->getKey());
        $reponse->assertJsonPath('filiale.id', $this->filialeA->getKey());
        $reponse->assertJsonPath('comptes_actifs', 1);
        // pistes_actives : 'en_cours' compte, 'gagnee' EXCLUE.
        $reponse->assertJsonPath('pistes_actives', 1);
        $reponse->assertJsonPath('kpis.actions_en_retard.nombre', 1);

        // activites_semaine : deux activites cette semaine, AUCUNE les
        // quatre semaines precedentes -> moyenne nulle, 'en_progression'
        // (regle explicite de la decision du 14/10/2026).
        $reponse->assertJsonPath('kpis.activites_semaine.periode_courante', 2);
        $reponse->assertJsonPath('kpis.activites_semaine.periode_precedente', 0);
        $reponse->assertJsonPath('tendance', 'en_progression');

        // frequence_hebdomadaire : BORNE A DIX SEMAINES, LA DERNIERE (semaine
        // courante) PARTAGE LA MEME AGREGATION QUE kpis.activites_semaine —
        // AUCUN SECOND CALCUL (voir Modules\Suivi\Services\TableauDeBord::
        // frequenceHebdomadaire()).
        $serie = $reponse->json('frequence_hebdomadaire');
        $this->assertCount(10, $serie);
        $derniereSemaine = $serie[9];
        $this->assertSame(2, $derniereSemaine['total']);
        $this->assertSame(0, $derniereSemaine['moyenne_glissante_4_semaines']);
        $this->assertSame(
            $reponse->json('kpis.activites_semaine.periode_courante'),
            $derniereSemaine['total']
        );
        $this->assertSame(
            $reponse->json('kpis.activites_semaine.periode_precedente'),
            $derniereSemaine['moyenne_glissante_4_semaines']
        );

        // devis_emis_30j : 2 000 000 (emis) + 1 000 000 (accepte, egalement
        // emis il y a 10 jours) = 3 000 000 sur la fenetre courante ; 500 000
        // sur la fenetre precedente.
        $reponse->assertJsonPath('kpis.devis_emis_30j.periode_courante', 3_000_000);
        $reponse->assertJsonPath('kpis.devis_emis_30j.periode_precedente', 500_000);
        $reponse->assertJsonPath('evolution_30_jours.devis_emis.periode_courante', 3_000_000);

        // couverture_decisionnelle_30j : AUCUN spectre de decision pour la
        // piste -> denominateur nul -> null (jamais 0, jamais une erreur).
        $reponse->assertJsonPath('kpis.couverture_decisionnelle_30j.valeur', null);
        $reponse->assertJsonPath('kpis.couverture_decisionnelle_30j.denominateur', 0);

        // visites_demonstrations : une seule activite 'compte_rdv' cette
        // semaine, dans la fenetre des 30 jours courants.
        $reponse->assertJsonPath('evolution_30_jours.visites_demonstrations.periode_courante', 1);
        $reponse->assertJsonPath('evolution_30_jours.activites_enregistrees.periode_courante', 2);

        // transformation_6_mois : le mois civil courant porte UN devis
        // accepte sur DEUX devis emis (le devis 'emis' simple ET le devis
        // 'accepte', tous deux emis dans les 10 derniers jours) -> 1/2.
        $moisCourant = now()->format('Y-m');
        $transformation = array_column($reponse->json('transformation_6_mois'), null, 'mois');
        $this->assertSame(2, $transformation[$moisCourant]['taux_transformation']['denominateur']);
        $this->assertSame(1, $transformation[$moisCourant]['taux_transformation']['numerateur']);

        $devisParMois = array_column($reponse->json('devis_emis_par_mois'), null, 'mois');
        $this->assertSame(2, $devisParMois[$moisCourant]['nombre']);
        $this->assertSame(3_000_000, $devisParMois[$moisCourant]['montant_total_ht']);
        $this->assertCount(6, $reponse->json('transformation_6_mois'));
        $this->assertCount(6, $reponse->json('devis_emis_par_mois'));

        // dernieres_activites : BORNE A 5, la plus recente en tete,
        // rattachement discrimine piste/tiers.
        $dernieres = $reponse->json('dernieres_activites');
        $this->assertCount(2, $dernieres);
        $rattachements = array_column($dernieres, 'rattachement');
        $types = array_column($rattachements, 'type');
        $this->assertContains('piste', $types);
        $this->assertContains('tiers', $types);

        // pistes_en_cours : REUTILISE mes_pistes_recentes (ARB-L7-12), MEME
        // SCHEMA que TableauBordCommercialSuivi.
        $this->assertNotEmpty($reponse->json('pistes_en_cours'));
    }

    public function test_commercial_sans_aucune_donnee_rend_200_avec_des_zeros_et_des_null_corrects(): void
    {
        $bob = $this->utilisateur($this->filialeA, 'commercial');

        $reponse = $this->requeteAvec($bob)->getJson('/api/v1/suivi/tableaux-de-bord/commercial/fiche');

        $reponse->assertOk();
        $reponse->assertJsonPath('equipe', null);
        $reponse->assertJsonPath('responsable', null);
        $reponse->assertJsonPath('comptes_actifs', 0);
        $reponse->assertJsonPath('pistes_actives', 0);
        $reponse->assertJsonPath('devis_emis.nombre', 0);
        $reponse->assertJsonPath('devis_emis.montant_total_ht', 0);
        $reponse->assertJsonPath('regularite_semaines', 0);
        $reponse->assertJsonPath('tendance', 'stable');
        $reponse->assertJsonPath('kpis.activites_semaine.periode_courante', 0);
        $reponse->assertJsonPath('kpis.activites_semaine.variation.valeur', null);

        // frequence_hebdomadaire : DIX SEMAINES ZERO-REMPLIES (jamais une
        // semaine absente), AUCUNE moyenne glissante synthetique autre que 0.
        $serie = $reponse->json('frequence_hebdomadaire');
        $this->assertCount(10, $serie);
        foreach ($serie as $semaine) {
            $this->assertSame(0, $semaine['total']);
            $this->assertSame([], $semaine['par_type']);
            $this->assertSame(0, $semaine['moyenne_glissante_4_semaines']);
            $this->assertArrayHasKey('du', $semaine['semaine']);
            $this->assertArrayHasKey('au', $semaine['semaine']);
        }
        $reponse->assertJsonPath('kpis.devis_emis_30j.periode_courante', 0);
        $reponse->assertJsonPath('kpis.devis_emis_30j.variation.valeur', null);
        $reponse->assertJsonPath('kpis.taux_transformation_30j.commercial.valeur', null);
        $reponse->assertJsonPath('kpis.actions_en_retard.nombre', 0);
        $reponse->assertJsonPath('kpis.couverture_decisionnelle_30j.valeur', null);
        $reponse->assertJsonPath('evolution_30_jours.activites_enregistrees.periode_courante', 0);
        $reponse->assertJsonPath('evolution_30_jours.taux_transformation.periode_courante.valeur', null);
        $reponse->assertJsonPath('evolution_30_jours.taux_transformation.evolution_points', null);
        $reponse->assertJsonPath('evolution_30_jours.delai_premier_contact_offre.evolution_jours', null);
        $reponse->assertJsonPath('dernieres_activites', []);
        $reponse->assertJsonPath('pistes_en_cours', []);

        foreach ($reponse->json('transformation_6_mois') as $ligne) {
            $this->assertSame(0, $ligne['taux_transformation']['denominateur']);
            $this->assertNull($ligne['taux_transformation']['valeur']);
        }

        foreach ($reponse->json('devis_emis_par_mois') as $ligne) {
            $this->assertSame(0, $ligne['nombre']);
            $this->assertSame(0, $ligne['montant_total_ht']);
        }
    }

    public function test_commercial_qui_designe_un_collegue_recoit_403(): void
    {
        $alice = $this->utilisateur($this->filialeA, 'commercial');
        $bob = $this->utilisateur($this->filialeA, 'commercial');

        $this->requeteAvec($alice)
            ->getJson('/api/v1/suivi/tableaux-de-bord/commercial/fiche?commercial_id='.$bob->getKey())
            ->assertStatus(403);
    }

    public function test_commercial_id_inexistant_recoit_403_indiscernable_dun_hors_perimetre(): void
    {
        $alice = $this->utilisateur($this->filialeA, 'commercial');

        $this->requeteAvec($alice)
            ->getJson('/api/v1/suivi/tableaux-de-bord/commercial/fiche?commercial_id=999999')
            ->assertStatus(403);
    }

    public function test_responsable_commercial_consulte_un_membre_de_son_equipe(): void
    {
        $equipe = Equipe::factory()->for($this->filialeA, 'filiale')->create();
        $responsable = $this->utilisateur($this->filialeA, 'responsable_commercial', $equipe);
        $membre = $this->utilisateur($this->filialeA, 'commercial', $equipe);

        $reponse = $this->requeteAvec($responsable)
            ->getJson('/api/v1/suivi/tableaux-de-bord/commercial/fiche?commercial_id='.$membre->getKey());

        $reponse->assertOk();
        $reponse->assertJsonPath('commercial.id', $membre->getKey());
    }

    public function test_commercial_id_non_entier_rend_422(): void
    {
        $alice = $this->utilisateur($this->filialeA, 'commercial');

        $this->requeteAvec($alice)
            ->getJson('/api/v1/suivi/tableaux-de-bord/commercial/fiche?commercial_id=abc')
            ->assertStatus(422);
    }

    public function test_sans_jeton_rend_401(): void
    {
        $this->getJson('/api/v1/suivi/tableaux-de-bord/commercial/fiche')
            ->assertStatus(401);
    }

    public function test_module_suivi_inactif_rend_404_jamais_403(): void
    {
        ModuleFiliale::query()->where('filiale_id', $this->filialeA->getKey())->where('module', 'suivi')->update(['actif' => false]);

        $alice = $this->utilisateur($this->filialeA, 'commercial');

        $this->requeteAvec($alice)
            ->getJson('/api/v1/suivi/tableaux-de-bord/commercial/fiche')
            ->assertStatus(404);
    }

    public function test_regularite_semaines_s_arrete_a_la_premiere_semaine_sans_activite(): void
    {
        $alice = $this->utilisateur($this->filialeA, 'commercial');
        $tiers = Tiers::factory()->for($this->filialeA, 'filiale')->create();
        $type = TypeActivite::factory()->for($this->filialeA, 'filiale')->create();

        // Semaine courante (W0) : une activite.
        Activite::factory()->for($this->filialeA, 'filiale')->for($type, 'typeActivite')->for($tiers, 'tiers')->create([
            'auteur_id' => $alice->getKey(), 'date_heure' => now(),
        ]);
        // W-1 : une activite.
        Activite::factory()->for($this->filialeA, 'filiale')->for($type, 'typeActivite')->for($tiers, 'tiers')->create([
            'auteur_id' => $alice->getKey(), 'date_heure' => now()->subWeek(),
        ]);
        // W-2 : AUCUNE activite (le decompte doit s'arreter ici).
        // W-3 : une activite, ne doit PAS etre comptee (rupture avant).
        Activite::factory()->for($this->filialeA, 'filiale')->for($type, 'typeActivite')->for($tiers, 'tiers')->create([
            'auteur_id' => $alice->getKey(), 'date_heure' => now()->subWeeks(3),
        ]);

        $reponse = $this->requeteAvec($alice)->getJson('/api/v1/suivi/tableaux-de-bord/commercial/fiche');

        $reponse->assertOk();
        $reponse->assertJsonPath('regularite_semaines', 2);
    }

    public function test_regularite_semaines_part_de_la_derniere_semaine_complete_si_la_semaine_courante_est_vide(): void
    {
        $alice = $this->utilisateur($this->filialeA, 'commercial');
        $tiers = Tiers::factory()->for($this->filialeA, 'filiale')->create();
        $type = TypeActivite::factory()->for($this->filialeA, 'filiale')->create();

        // Semaine courante (W0) : AUCUNE activite.
        // W-1 : une activite -> le decompte part de la, puisque W0 est vide.
        Activite::factory()->for($this->filialeA, 'filiale')->for($type, 'typeActivite')->for($tiers, 'tiers')->create([
            'auteur_id' => $alice->getKey(), 'date_heure' => now()->subWeek(),
        ]);

        $reponse = $this->requeteAvec($alice)->getJson('/api/v1/suivi/tableaux-de-bord/commercial/fiche');

        $reponse->assertOk();
        $reponse->assertJsonPath('regularite_semaines', 1);
    }

    /**
     * Seuils +-15 % (ADR-L7-09, arithmetique entiere) : moyenne des quatre
     * semaines precedentes = 10 (40 activites reparties sur quatre
     * semaines). Bande [8.5, 11.5] -> 10 est STABLE, 12 est EN PROGRESSION
     * (> +15 %), 8 est EN BAISSE (< -15 %).
     *
     * UN SEUL Tiers PARTAGE PAR TOUTES LES ACTIVITES DE CE TEST (passe
     * explicitement via ->for($tiers, 'tiers')) : Modules\Core\Models\
     * Activite::tiers_id est NOT NULL et Database\Factories\Core\
     * ActiviteFactory le fait defaut a Tiers::factory() quand il n'est pas
     * fourni — sur ~150 activites creees par ce test, laisser ce defaut
     * cascaderait en ~150 Tiers ET ~150 Filiale (Database\Factories\Core\
     * TiersFactory par defaut sur Filiale::factory()), epuisant le pool
     * NUMERIQUE A DEUX CHIFFRES ('##', cent valeurs) du code unique de
     * Database\Factories\Core\FilialeFactory — FRAGILITE DEJA PRESENTE DANS
     * CETTE FACTORY PARTAGEE, SIGNALEE ICI SANS ETRE CORRIGEE (hors
     * perimetre de cette mission), ET CONTOURNEE DANS CE TEST EN FIXANT
     * EXPLICITEMENT LE Tiers.
     */
    public function test_tendance_respecte_les_seuils_de_quinze_pourcent(): void
    {
        $casParTendance = ['stable' => 10, 'en_progression' => 12, 'en_baisse' => 8];

        foreach ($casParTendance as $tendanceAttendue => $activitesSemaineCourante) {
            $commercial = $this->utilisateur($this->filialeA, 'commercial');
            $tiers = Tiers::factory()->for($this->filialeA, 'filiale')->create();
            $type = TypeActivite::factory()->for($this->filialeA, 'filiale')->create();

            for ($semaine = 1; $semaine <= 4; $semaine++) {
                Activite::factory()->for($this->filialeA, 'filiale')->for($type, 'typeActivite')->for($tiers, 'tiers')->count(10)->create([
                    'auteur_id' => $commercial->getKey(), 'date_heure' => now()->subWeeks($semaine),
                ]);
            }

            Activite::factory()->for($this->filialeA, 'filiale')->for($type, 'typeActivite')->for($tiers, 'tiers')->count($activitesSemaineCourante)->create([
                'auteur_id' => $commercial->getKey(), 'date_heure' => now(),
            ]);

            $reponse = $this->requeteAvec($commercial)->getJson('/api/v1/suivi/tableaux-de-bord/commercial/fiche');

            $reponse->assertOk();
            $reponse->assertJsonPath('tendance', $tendanceAttendue);
            $reponse->assertJsonPath('kpis.activites_semaine.periode_courante', $activitesSemaineCourante);
            $reponse->assertJsonPath('kpis.activites_semaine.periode_precedente', 10);
        }
    }

    /**
     * frequence_hebdomadaire interroge UNE FENETRE DE 14 SEMAINES (10
     * affichees + 4 de tampon JAMAIS affichees) pour que LE TOUT PREMIER
     * point de la serie dispose, lui aussi, d'une moyenne_glissante_4_
     * semaines calculee sur un VRAI historique anterieur — jamais null, ni
     * une donnee synthetique par insuffisance de fenetre (decision
     * utilisateur explicite, 14/10/2026, docs/decisions.md).
     *
     * Semaines TAMPON (W-13 a W-10, jamais affichees) : 3+3+2+2 = 10
     * activites -> moyenne glissante arrondie DEMI-SUPERIEUR (ADR-L7-09,
     * arithmetique entiere) du premier point affiche (W-9) =
     * intdiv(2*10+4, 2*4) = 3.
     */
    public function test_frequence_hebdomadaire_calcule_la_moyenne_glissante_du_premier_point_sur_un_historique_tampon_reel(): void
    {
        $commercial = $this->utilisateur($this->filialeA, 'commercial');
        $tiers = Tiers::factory()->for($this->filialeA, 'filiale')->create();
        $type = TypeActivite::factory()->for($this->filialeA, 'filiale')->create();

        $activitesTampon = [13 => 3, 12 => 3, 11 => 2, 10 => 2];

        foreach ($activitesTampon as $semainesEnArriere => $nombre) {
            Activite::factory()->for($this->filialeA, 'filiale')->for($type, 'typeActivite')->for($tiers, 'tiers')->count($nombre)->create([
                'auteur_id' => $commercial->getKey(), 'date_heure' => now()->subWeeks($semainesEnArriere),
            ]);
        }

        // W-9 : premiere semaine AFFICHEE (frequence_hebdomadaire[0]).
        Activite::factory()->for($this->filialeA, 'filiale')->for($type, 'typeActivite')->for($tiers, 'tiers')->count(5)->create([
            'auteur_id' => $commercial->getKey(), 'date_heure' => now()->subWeeks(9),
        ]);

        $reponse = $this->requeteAvec($commercial)->getJson('/api/v1/suivi/tableaux-de-bord/commercial/fiche');

        $reponse->assertOk();

        $serie = $reponse->json('frequence_hebdomadaire');
        $this->assertCount(10, $serie);

        $premierPointAffiche = $serie[0];
        $this->assertSame(5, $premierPointAffiche['total']);
        $this->assertCount(1, $premierPointAffiche['par_type']);
        $this->assertSame(5, $premierPointAffiche['par_type'][0]['nombre']);
        // LA VERIFICATION CENTRALE : moyenne calculee sur de VRAIES donnees
        // anterieures (le tampon), jamais 0/null par defaut de fenetre
        // insuffisante — alors meme qu'AUCUNE activite n'existe plus loin
        // dans le passe que W-13.
        $this->assertSame(3, $premierPointAffiche['moyenne_glissante_4_semaines']);

        $attenduDu = now()->subWeeks(9)->startOfWeek(Carbon::MONDAY)->toDateString();
        $attenduAu = now()->subWeeks(9)->startOfWeek(Carbon::MONDAY)->addDays(6)->toDateString();
        $this->assertSame($attenduDu, $premierPointAffiche['semaine']['du']);
        $this->assertSame($attenduAu, $premierPointAffiche['semaine']['au']);

        // La semaine courante (dernier point) reste coherente avec
        // kpis.activites_semaine — MEME CALCUL, AUCUN SECOND.
        $dernierPoint = $serie[9];
        $this->assertSame($reponse->json('kpis.activites_semaine.periode_courante'), $dernierPoint['total']);
        $this->assertSame($reponse->json('kpis.activites_semaine.periode_precedente'), $dernierPoint['moyenne_glissante_4_semaines']);
    }
}
