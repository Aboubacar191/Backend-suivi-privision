<?php

namespace Tests\Feature\Suivi;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Core\Models\Activite;
use Modules\Core\Models\Devis;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Groupe;
use Modules\Core\Models\ModuleFiliale;
use Modules\Core\Models\PerimetreSupervision;
use Modules\Core\Models\Piste;
use Modules\Core\Models\Utilisateur;
use Modules\Suivi\Models\ActionSuivi;
use Tests\Support\CreeLesRoles;
use Tests\TestCase;

/**
 * API-L7 operationId=classementCommerciauxSuivi — GET /suivi/tableaux-de-
 * bord/classement-commerciaux (mission BI dirigeant_groupe, 13/10/2026,
 * decision utilisateur explicite). MEME STRUCTURE QUE
 * Tests\Feature\Suivi\TableauDeBordGroupeTest, IMITEE A DESSEIN : meme
 * middleware dedie, meme Policy (voirGroupe), meme doctrine de perimetre.
 *
 * ADDENDUM (14/10/2026, decision utilisateur explicite — reproduction
 * fidele de capture_groupe_classement_commerciaux.png) : score_global,
 * evolution_rang et ?filiale_id, voir les quatre tests ajoutes en fin de
 * classe. Le premier test ci-dessous, EXISTANT, EST MIS A JOUR (renomme,
 * assertions etendues) pour refleter le NOUVEAU TRI PAR score_global
 * DECROISSANT (remplace montant_devis_accepte decroissant, x-ruptures-de-
 * compatibilite d'API-L7.json version 2.0.0) — LES DONNEES DE FIXTURE NE
 * CHANGENT PAS, SEULES LES ASSERTIONS DE TRI ET LES NOUVEAUX CHAMPS LE
 * SONT (l'ordre reste, par coincidence arithmetique verifiee ci-dessous,
 * IDENTIQUE a l'ancien tri sur ce jeu de donnees precis : commercial1=83,
 * commercial2=42, commercial3=0).
 */
class ClassementCommerciauxTest extends TestCase
{
    use CreeLesRoles;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->creeLesRoles();
    }

    public function test_classement_une_ligne_par_commercial_triee_par_score_global_decroissant(): void
    {
        $groupe = Groupe::factory()->create();
        $filialeA = Filiale::factory()->for($groupe)->create();
        $filialeB = Filiale::factory()->for($groupe)->create();

        foreach ([$filialeA, $filialeB] as $filiale) {
            ModuleFiliale::query()->create(['filiale_id' => $filiale->getKey(), 'module' => 'suivi', 'actif' => true]);
        }

        // A1 (filiale A) : LE MEILLEUR DU CLASSEMENT — 2 devis emis
        // (1 000 000 + accepte a 2 000 000), 1 action en retard, 3
        // activites. montant_devis_accepte = 2 000 000.
        // score_global = 83 (verifie arithmetiquement ci-dessous : ratios
        // devis=10000/10000 (max), transfo=5000/10000 (max=commercial2),
        // activite=10000/10000 (max) -> scoreE4=35*10000+35*5000+30*10000
        // =825000 -> intdiv(2*825000+10000,20000)=83 exactement).
        $commercial1 = Utilisateur::factory()->create(['filiale_id' => $filialeA->getKey()]);
        $commercial1->assignRole('commercial');
        $pisteA1 = Piste::factory()->for($filialeA, 'filiale')->create(['porteur_id' => $commercial1->getKey()]);
        Devis::factory()->for($filialeA, 'filiale')->for($pisteA1, 'piste')->emis()->create(['total_ht' => 500000]);
        Devis::factory()->for($filialeA, 'filiale')->for($pisteA1, 'piste')->emis()->create([
            'statut' => 'accepte',
            'date_acceptation' => now()->toDateString(),
            'total_ht' => 2000000,
        ]);
        ActionSuivi::factory()->for($filialeA, 'filiale')->for($pisteA1, 'piste')->create([
            'responsable_id' => $commercial1->getKey(),
            'statut' => 'a_faire',
            'echeance' => now()->subDays(2)->toDateString(),
        ]);
        Activite::factory()->for($filialeA, 'filiale')->for($pisteA1, 'piste')->count(3)->create(['auteur_id' => $commercial1->getKey()]);

        // A2 (filiale A) : UN SEUL devis, ACCEPTE, montant_devis_accepte =
        // 500 000 — AUCUNE action, AUCUNE activite, AUCUN portefeuille.
        // score_global = 42 (taux_transformation = 1.0000, LE MEILLEUR DU
        // PERIMETRE -> ratio transfo = 10000/10000 ; devis = 500000/2500000
        // = 2000/10000 ; activite = 0/3 = 0 -> scoreE4=35*2000+35*10000+0
        // =420000 -> intdiv(2*420000+10000,20000)=42 exactement).
        $commercial2 = Utilisateur::factory()->create(['filiale_id' => $filialeA->getKey()]);
        $commercial2->assignRole('commercial');
        $pisteA2 = Piste::factory()->for($filialeA, 'filiale')->create(['porteur_id' => $commercial2->getKey()]);
        Devis::factory()->for($filialeA, 'filiale')->for($pisteA2, 'piste')->emis()->create([
            'statut' => 'accepte',
            'date_acceptation' => now()->toDateString(),
            'total_ht' => 500000,
        ]);

        // B1 (filiale B) : AUCUNE DONNEE DU TOUT — DOIT APPARAITRE A ZERO
        // PARTOUT, JAMAIS ABSENT DE LA LISTE. score_global = 0 (tous les
        // ratios valent 0, scoreE4=0 -> intdiv(10000,20000)=0).
        $commercial3 = Utilisateur::factory()->create(['filiale_id' => $filialeB->getKey()]);
        $commercial3->assignRole('commercial');

        // dg_filiale de la filiale A : NE DOIT PAS APPARAITRE (role
        // 'commercial' seul est compte, EF decision du brief).
        $dgFiliale = Utilisateur::factory()->create(['filiale_id' => $filialeA->getKey()]);
        $dgFiliale->assignRole('dg_filiale');

        $admin = Utilisateur::factory()->compteGroupe()->create();
        $dirigeant = Utilisateur::factory()->compteGroupe()->create();
        $dirigeant->assignRole('dirigeant_groupe');

        foreach ([$filialeA, $filialeB] as $filiale) {
            PerimetreSupervision::query()->create([
                'utilisateur_id' => $dirigeant->getKey(),
                'filiale_id' => $filiale->getKey(),
                'attribue_par' => $admin->getKey(),
                'attribue_at' => now(),
            ]);
        }

        $jeton = $dirigeant->createToken('api')->plainTextToken;

        $reponse = $this->withHeader('Authorization', 'Bearer '.$jeton)
            ->getJson('/api/v1/suivi/tableaux-de-bord/classement-commerciaux');

        $reponse->assertOk();
        $reponse->assertJsonCount(3, 'classement');
        $reponse->assertJsonPath('filiales_retenues', 2);

        // TRI PAR score_global DECROISSANT (ADDENDUM 14/10/2026) : A1, A2,
        // B1 — MEME ORDRE QUE L'ANCIEN TRI PAR montant_devis_accepte SUR CE
        // JEU DE DONNEES PRECIS, PURE COINCIDENCE ARITHMETIQUE VERIFIEE
        // CI-DESSUS, PAS UNE GARANTIE GENERALE (voir les tests dedies au
        // score_global ci-dessous pour un cas ou l'ordre DIFFERE).
        $reponse->assertJsonPath('classement.0.commercial.id', $commercial1->getKey());
        $reponse->assertJsonPath('classement.0.score_global', 83);
        $reponse->assertJsonPath('classement.0.evolution_rang', null);
        $reponse->assertJsonPath('classement.0.montant_devis_accepte', 2000000);
        $reponse->assertJsonPath('classement.0.devis_emis.nombre', 2);
        $reponse->assertJsonPath('classement.0.devis_emis.montant_total_ht', 2500000);
        $reponse->assertJsonPath('classement.0.taux_transformation.valeur', '0.5000');
        $reponse->assertJsonPath('classement.0.taux_transformation.numerateur', 1);
        $reponse->assertJsonPath('classement.0.taux_transformation.denominateur', 2);
        $reponse->assertJsonPath('classement.0.actions_en_retard', 1);
        $reponse->assertJsonPath('classement.0.activites_total', 3);
        $reponse->assertJsonPath('classement.0.portefeuille', 0);
        $reponse->assertJsonPath('classement.0.comptes_non_travailles', 0);
        $reponse->assertJsonPath('classement.0.filiale.id', $filialeA->getKey());
        $reponse->assertJsonPath('classement.0.filiale.raison_sociale', $filialeA->raison_sociale);

        $reponse->assertJsonPath('classement.1.commercial.id', $commercial2->getKey());
        $reponse->assertJsonPath('classement.1.score_global', 42);
        $reponse->assertJsonPath('classement.1.evolution_rang', null);
        $reponse->assertJsonPath('classement.1.montant_devis_accepte', 500000);
        $reponse->assertJsonPath('classement.1.devis_emis.nombre', 1);
        $reponse->assertJsonPath('classement.1.devis_emis.montant_total_ht', 500000);
        $reponse->assertJsonPath('classement.1.taux_transformation.valeur', '1.0000');
        $reponse->assertJsonPath('classement.1.actions_en_retard', 0);
        $reponse->assertJsonPath('classement.1.activites_total', 0);

        // B1 — COMMERCIAL SANS AUCUNE DONNEE : PRESENT, A ZERO PARTOUT.
        $reponse->assertJsonPath('classement.2.commercial.id', $commercial3->getKey());
        $reponse->assertJsonPath('classement.2.score_global', 0);
        $reponse->assertJsonPath('classement.2.evolution_rang', null);
        $reponse->assertJsonPath('classement.2.filiale.id', $filialeB->getKey());
        $reponse->assertJsonPath('classement.2.montant_devis_accepte', 0);
        $reponse->assertJsonPath('classement.2.devis_emis.nombre', 0);
        $reponse->assertJsonPath('classement.2.devis_emis.montant_total_ht', 0);
        $reponse->assertJsonPath('classement.2.taux_transformation.valeur', null);
        $reponse->assertJsonPath('classement.2.taux_transformation.numerateur', 0);
        $reponse->assertJsonPath('classement.2.taux_transformation.denominateur', 0);
        $reponse->assertJsonPath('classement.2.portefeuille', 0);
        $reponse->assertJsonPath('classement.2.actions_en_retard', 0);
        $reponse->assertJsonPath('classement.2.comptes_non_travailles', 0);
        $reponse->assertJsonPath('classement.2.activites_total', 0);

        // dg_filiale (role non commercial) N'APPARAIT NULLE PART.
        $corps = $reponse->json();
        $idsRendus = array_column(array_column($corps['classement'], 'commercial'), 'id');
        $this->assertNotContains($dgFiliale->getKey(), $idsRendus);
    }

    // PERIMETRE DE SUPERVISION NON VIDE (module actif sur la filiale) MAIS
    // SANS AUCUN COMMERCIAL DANS CETTE FILIALE -> 200 AVEC classement = [],
    // JAMAIS UNE ERREUR : un perimetre sans commercial est un etat legitime.
    // DISTINCT du perimetre DE SUPERVISION ENTIEREMENT VIDE (aucune ligne
    // core_perimetre_supervision), qui reste un 404 par le middleware
    // module.consolide (meme middleware que /groupe, voir
    // TableauDeBordGroupeTest::test_perimetre_vide_rend_404 — ce
    // comportement n'est pas re-teste ici, il est partage et deja couvert).
    public function test_perimetre_sans_commercial_rend_200_classement_vide(): void
    {
        $groupe = Groupe::factory()->create();
        $filiale = Filiale::factory()->for($groupe)->create();
        ModuleFiliale::query()->create(['filiale_id' => $filiale->getKey(), 'module' => 'suivi', 'actif' => true]);

        $admin = Utilisateur::factory()->compteGroupe()->create();
        $dirigeant = Utilisateur::factory()->compteGroupe()->create();
        $dirigeant->assignRole('dirigeant_groupe');

        PerimetreSupervision::query()->create([
            'utilisateur_id' => $dirigeant->getKey(),
            'filiale_id' => $filiale->getKey(),
            'attribue_par' => $admin->getKey(),
            'attribue_at' => now(),
        ]);

        $jeton = $dirigeant->createToken('api')->plainTextToken;

        $reponse = $this->withHeader('Authorization', 'Bearer '.$jeton)
            ->getJson('/api/v1/suivi/tableaux-de-bord/classement-commerciaux');

        $reponse->assertOk();
        $reponse->assertJsonPath('filiales_retenues', 1);
        $reponse->assertJsonCount(0, 'classement');
    }

    // admin_groupe REFUSE AVEC LE MEME CODE QUE /groupe (ADR-L1-11) : 404,
    // le middleware module.consolide s'executant AVANT la Policy et
    // perimetreDeSupervision() rendant [] pour un compte qui ne porte pas
    // dirigeant_groupe.
    public function test_admin_groupe_refuse_meme_code_que_groupe(): void
    {
        $groupe = Groupe::factory()->create();
        $filiale = Filiale::factory()->for($groupe)->create();
        ModuleFiliale::query()->create(['filiale_id' => $filiale->getKey(), 'module' => 'suivi', 'actif' => true]);

        $admin = Utilisateur::factory()->compteGroupe()->create();
        $admin->assignRole('admin_groupe');
        $jeton = $admin->createToken('api')->plainTextToken;

        $reponse = $this->withHeader('Authorization', 'Bearer '.$jeton)
            ->getJson('/api/v1/suivi/tableaux-de-bord/classement-commerciaux');

        $reponse->assertStatus(404);
    }

    /**
     * ADDENDUM (14/10/2026, decision utilisateur explicite — reproduction
     * fidele de capture_groupe_classement_commerciaux.png) — VERIFICATION
     * ISOLEE DE LA FORMULE DE score_global SUR UN JEU DE DONNEES SIMPLE ET
     * DETERMINISTE, CHOISI POUR QUE LE SCORE ATTENDU NE SOIT PAS UN ENTIER
     * « ROND » PAR HASARD (36 % / 42 % du jeu precedent) : les trois valeurs
     * (100 / 56 / 6) SONT CALCULEES A LA MAIN CI-DESSOUS, ARITHMETIQUE
     * ENTIERE IDENTIQUE A Modules\Suivi\Services\TableauDeBord::
     * scoreGlobalParCommercial() (intdiv, arrondi demi superieur une seule
     * fois a la fin).
     *
     * C1 (meilleur partout) : devis_emis.montant_total_ht = 1 000 000 (max),
     * taux_transformation = 1/2 = 0.5000 (max, tauxE4=5000), activites = 10
     * (max). Tous les ratios valent 10000/10000 (le maximum lui-meme) ->
     * scoreE4 = 35*10000+35*10000+30*10000 = 1 000 000 -> score = 100.
     *
     * C2 : devis_emis.montant_total_ht = 500 000 (ratio = 5000/10000 car
     * 500000*10000/1000000=5000), taux_transformation = 1/3 = 0.3333
     * (tauxE4 = intdiv(2*1*10000+3, 6) = 3333, ratio relatif au max 5000 =
     * intdiv(3333*10000, 5000) = 6666), activites = 5 (ratio = 5000/10000
     * car 5*10000/10=5000) -> scoreE4 = 35*5000+35*6666+30*5000 = 558310
     * -> score = intdiv(2*558310+10000, 20000) = intdiv(1126620, 20000)
     * = 56.
     *
     * C3 : AUCUN DEVIS EMIS (taux_transformation.valeur = null, ratio devis
     * et ratio transfo valent 0 — « reste classe, ratio NON EXCLU »),
     * activites = 2 (ratio = 2000/10000 car 2*10000/10=2000) -> scoreE4 =
     * 35*0+35*0+30*2000 = 60000 -> score = intdiv(2*60000+10000, 20000)
     * = intdiv(130000, 20000) = 6 — REDUIT, JAMAIS NUL, car l'activite
     * seule contribue encore : « un commercial sans devis emis reste
     * classe, avec un score reduit » (texte exact de la capture).
     */
    public function test_score_global_suit_la_formule_de_la_capture_sur_un_jeu_de_donnees_deterministe(): void
    {
        $groupe = Groupe::factory()->create();
        $filiale = Filiale::factory()->for($groupe)->create();
        ModuleFiliale::query()->create(['filiale_id' => $filiale->getKey(), 'module' => 'suivi', 'actif' => true]);

        // C1 : 2 devis emis (600 000 + 400 000 = 1 000 000), 1 accepte.
        $c1 = Utilisateur::factory()->create(['filiale_id' => $filiale->getKey()]);
        $c1->assignRole('commercial');
        $pisteC1 = Piste::factory()->for($filiale, 'filiale')->create(['porteur_id' => $c1->getKey()]);
        Devis::factory()->for($filiale, 'filiale')->for($pisteC1, 'piste')->emis()->create([
            'statut' => 'accepte',
            'date_acceptation' => now()->toDateString(),
            'total_ht' => 600000,
        ]);
        Devis::factory()->for($filiale, 'filiale')->for($pisteC1, 'piste')->emis()->create(['total_ht' => 400000]);
        Activite::factory()->for($filiale, 'filiale')->for($pisteC1, 'piste')->count(10)->create(['auteur_id' => $c1->getKey()]);

        // C2 : 3 devis emis (166 000 + 167 000 + 167 000 = 500 000), 1 accepte.
        $c2 = Utilisateur::factory()->create(['filiale_id' => $filiale->getKey()]);
        $c2->assignRole('commercial');
        $pisteC2 = Piste::factory()->for($filiale, 'filiale')->create(['porteur_id' => $c2->getKey()]);
        Devis::factory()->for($filiale, 'filiale')->for($pisteC2, 'piste')->emis()->create([
            'statut' => 'accepte',
            'date_acceptation' => now()->toDateString(),
            'total_ht' => 166000,
        ]);
        Devis::factory()->for($filiale, 'filiale')->for($pisteC2, 'piste')->emis()->create(['total_ht' => 167000]);
        Devis::factory()->for($filiale, 'filiale')->for($pisteC2, 'piste')->emis()->create(['total_ht' => 167000]);
        Activite::factory()->for($filiale, 'filiale')->for($pisteC2, 'piste')->count(5)->create(['auteur_id' => $c2->getKey()]);

        // C3 : AUCUN devis, 2 activites seulement.
        $c3 = Utilisateur::factory()->create(['filiale_id' => $filiale->getKey()]);
        $c3->assignRole('commercial');
        $pisteC3 = Piste::factory()->for($filiale, 'filiale')->create(['porteur_id' => $c3->getKey()]);
        Activite::factory()->for($filiale, 'filiale')->for($pisteC3, 'piste')->count(2)->create(['auteur_id' => $c3->getKey()]);

        $admin = Utilisateur::factory()->compteGroupe()->create();
        $dirigeant = Utilisateur::factory()->compteGroupe()->create();
        $dirigeant->assignRole('dirigeant_groupe');
        PerimetreSupervision::query()->create([
            'utilisateur_id' => $dirigeant->getKey(),
            'filiale_id' => $filiale->getKey(),
            'attribue_par' => $admin->getKey(),
            'attribue_at' => now(),
        ]);

        $jeton = $dirigeant->createToken('api')->plainTextToken;

        $reponse = $this->withHeader('Authorization', 'Bearer '.$jeton)
            ->getJson('/api/v1/suivi/tableaux-de-bord/classement-commerciaux');

        $reponse->assertOk();
        $reponse->assertJsonCount(3, 'classement');

        $reponse->assertJsonPath('classement.0.commercial.id', $c1->getKey());
        $reponse->assertJsonPath('classement.0.score_global', 100);

        $reponse->assertJsonPath('classement.1.commercial.id', $c2->getKey());
        $reponse->assertJsonPath('classement.1.score_global', 56);

        $reponse->assertJsonPath('classement.2.commercial.id', $c3->getKey());
        $reponse->assertJsonPath('classement.2.score_global', 6);
        $reponse->assertJsonPath('classement.2.taux_transformation.valeur', null);
        $reponse->assertJsonPath('classement.2.devis_emis.nombre', 0);
    }

    /**
     * ADDENDUM (14/10/2026, decision utilisateur explicite) — evolution_rang
     * : recalcule LE MEME CLASSEMENT (meme formule score_global) SUR LA
     * FENETRE DE 30 JOURS GLISSANTS PRECEDENTE ET COMPARE LES RANGS.
     *
     * Commercial A (ancien, cree il y a 300 jours) : un gros devis ANCIEN
     * (hors fenetre precedente, date_emission il y a 200 jours, 5 000 000)
     * PLUS un petit devis DANS la fenetre precedente (100 000). Son score
     * ACTUEL (non filtre par date : ?du/?au absents) cumule les deux
     * (5 100 000), SON SCORE DE LA FENETRE PRECEDENTE NE VOIT QUE LE PETIT
     * (100 000).
     *
     * Commercial B (ancien, cree il y a 300 jours egalement) : UN SEUL
     * devis, DANS la fenetre precedente (3 000 000) — DONC IDENTIQUE pour
     * le score ACTUEL et pour le score DE LA FENETRE PRECEDENTE.
     *
     * RESULTAT ATTENDU : ACTUELLEMENT A (5 100 000) > B (3 000 000) donc
     * rang_actuel(A)=1, rang_actuel(B)=2. DANS LA FENETRE PRECEDENTE,
     * B (3 000 000) > A (100 000) donc rang_precedent(A)=2,
     * rang_precedent(B)=1 — INVERSION COMPLETE, delta(A)=2-1=+1 (progression
     * d'un rang), delta(B)=1-2=-1 (recul d'un rang).
     *
     * Commercial C (NOUVEAU, cree il y a 5 jours seulement, bien APRES le
     * debut de la fenetre precedente) : AUCUNE DONNEE — evolution_rang DOIT
     * ETRE null (compte trop recent pour avoir existe dans la fenetre
     * precedente), PAS UN DELTA INVENTE.
     */
    public function test_evolution_rang_compare_la_fenetre_precedente_et_rend_null_pour_un_nouveau_commercial(): void
    {
        $groupe = Groupe::factory()->create();
        $filiale = Filiale::factory()->for($groupe)->create();
        ModuleFiliale::query()->create(['filiale_id' => $filiale->getKey(), 'module' => 'suivi', 'actif' => true]);

        $commercialA = Utilisateur::factory()->create(['filiale_id' => $filiale->getKey()]);
        $commercialA->assignRole('commercial');
        $commercialA->forceFill(['created_at' => now()->subDays(300)])->save();

        $pisteA = Piste::factory()->for($filiale, 'filiale')->create(['porteur_id' => $commercialA->getKey()]);
        $devisAAncien = Devis::factory()->for($filiale, 'filiale')->for($pisteA, 'piste')->emis()->create([
            'statut' => 'accepte',
            'date_acceptation' => now()->subDays(200)->toDateString(),
            'date_emission' => now()->subDays(200)->toDateString(),
            'total_ht' => 5000000,
        ]);
        $devisAPrecedent = Devis::factory()->for($filiale, 'filiale')->for($pisteA, 'piste')->emis()->create([
            'statut' => 'accepte',
            'date_acceptation' => now()->subDays(45)->toDateString(),
            'date_emission' => now()->subDays(45)->toDateString(),
            'total_ht' => 100000,
        ]);

        $commercialB = Utilisateur::factory()->create(['filiale_id' => $filiale->getKey()]);
        $commercialB->assignRole('commercial');
        $commercialB->forceFill(['created_at' => now()->subDays(300)])->save();

        $pisteB = Piste::factory()->for($filiale, 'filiale')->create(['porteur_id' => $commercialB->getKey()]);
        $devisBPrecedent = Devis::factory()->for($filiale, 'filiale')->for($pisteB, 'piste')->emis()->create([
            'statut' => 'accepte',
            'date_acceptation' => now()->subDays(45)->toDateString(),
            'date_emission' => now()->subDays(45)->toDateString(),
            'total_ht' => 3000000,
        ]);

        $commercialC = Utilisateur::factory()->create(['filiale_id' => $filiale->getKey()]);
        $commercialC->assignRole('commercial');
        $commercialC->forceFill(['created_at' => now()->subDays(5)])->save();

        $admin = Utilisateur::factory()->compteGroupe()->create();
        $dirigeant = Utilisateur::factory()->compteGroupe()->create();
        $dirigeant->assignRole('dirigeant_groupe');
        PerimetreSupervision::query()->create([
            'utilisateur_id' => $dirigeant->getKey(),
            'filiale_id' => $filiale->getKey(),
            'attribue_par' => $admin->getKey(),
            'attribue_at' => now(),
        ]);

        $jeton = $dirigeant->createToken('api')->plainTextToken;

        $reponse = $this->withHeader('Authorization', 'Bearer '.$jeton)
            ->getJson('/api/v1/suivi/tableaux-de-bord/classement-commerciaux');

        $reponse->assertOk();
        $reponse->assertJsonCount(3, 'classement');

        $parId = $reponse->collect('classement')->keyBy(fn (array $ligne): int => $ligne['commercial']['id']);

        // ACTUELLEMENT : A (5 100 000, non filtre) > B (3 000 000) > C (0).
        $reponse->assertJsonPath('classement.0.commercial.id', $commercialA->getKey());
        $reponse->assertJsonPath('classement.1.commercial.id', $commercialB->getKey());
        $reponse->assertJsonPath('classement.2.commercial.id', $commercialC->getKey());

        // A : rang_actuel=1, rang_precedent=2 (B l'emportait dans la fenetre
        // precedente), delta = 2 - 1 = +1 (progression).
        $this->assertSame(['rang_precedent' => 2, 'delta' => 1], $parId[$commercialA->getKey()]['evolution_rang']);

        // B : rang_actuel=2, rang_precedent=1, delta = 1 - 2 = -1 (recul).
        $this->assertSame(['rang_precedent' => 1, 'delta' => -1], $parId[$commercialB->getKey()]['evolution_rang']);

        // C : compte cree il y a 5 jours seulement, APRES le debut de la
        // fenetre precedente (~ J-59) -> evolution_rang = null, PAS UN
        // DELTA INVENTE.
        $this->assertNull($parId[$commercialC->getKey()]['evolution_rang']);
    }

    /**
     * ADDENDUM (14/10/2026, decision utilisateur explicite) — ?filiale_id
     * (FilialeIdFiltre, meme composant partage que GET /suivi/tableaux-de-
     * bord/groupe) INTERSECTE LE PERIMETRE EFFECTIF, JAMAIS AJOUTE : une
     * filiale HORS perimetre rend un ensemble VIDE (200), JAMAIS 403.
     */
    public function test_filiale_id_intersecte_le_perimetre_effectif(): void
    {
        $groupe = Groupe::factory()->create();
        $filialeA = Filiale::factory()->for($groupe)->create();
        $filialeB = Filiale::factory()->for($groupe)->create();
        $filialeHorsPerimetre = Filiale::factory()->for($groupe)->create();

        foreach ([$filialeA, $filialeB] as $filiale) {
            ModuleFiliale::query()->create(['filiale_id' => $filiale->getKey(), 'module' => 'suivi', 'actif' => true]);
        }

        $commercialA = Utilisateur::factory()->create(['filiale_id' => $filialeA->getKey()]);
        $commercialA->assignRole('commercial');

        $commercialB = Utilisateur::factory()->create(['filiale_id' => $filialeB->getKey()]);
        $commercialB->assignRole('commercial');

        $admin = Utilisateur::factory()->compteGroupe()->create();
        $dirigeant = Utilisateur::factory()->compteGroupe()->create();
        $dirigeant->assignRole('dirigeant_groupe');

        foreach ([$filialeA, $filialeB] as $filiale) {
            PerimetreSupervision::query()->create([
                'utilisateur_id' => $dirigeant->getKey(),
                'filiale_id' => $filiale->getKey(),
                'attribue_par' => $admin->getKey(),
                'attribue_at' => now(),
            ]);
        }

        $jeton = $dirigeant->createToken('api')->plainTextToken;

        // ?filiale_id=filialeA RESTREINT LE PERIMETRE A CETTE SEULE FILIALE.
        $reponseRestreinte = $this->withHeader('Authorization', 'Bearer '.$jeton)
            ->getJson('/api/v1/suivi/tableaux-de-bord/classement-commerciaux?filiale_id[]='.$filialeA->getKey());

        $reponseRestreinte->assertOk();
        $reponseRestreinte->assertJsonPath('filiales_retenues', 1);
        $reponseRestreinte->assertJsonCount(1, 'classement');
        $reponseRestreinte->assertJsonPath('classement.0.commercial.id', $commercialA->getKey());

        // ?filiale_id HORS PERIMETRE DE SUPERVISION -> ENSEMBLE VIDE, 200,
        // JAMAIS 403 (un filtre n'elargit ni ne revele jamais un perimetre).
        $reponseHorsPerimetre = $this->withHeader('Authorization', 'Bearer '.$jeton)
            ->getJson('/api/v1/suivi/tableaux-de-bord/classement-commerciaux?filiale_id[]='.$filialeHorsPerimetre->getKey());

        $reponseHorsPerimetre->assertOk();
        $reponseHorsPerimetre->assertJsonPath('filiales_retenues', 0);
        $reponseHorsPerimetre->assertJsonCount(0, 'classement');
    }
}
