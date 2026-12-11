<?php

namespace Tests\Feature\Suivi;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Modules\Core\Contracts\ResolveurParametreFiliale;
use Modules\Core\Models\Activite;
use Modules\Core\Models\Devis;
use Modules\Core\Models\Equipe;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Groupe;
use Modules\Core\Models\HistoriqueStatutTiers;
use Modules\Core\Models\ModuleFiliale;
use Modules\Core\Models\PerimetreSupervision;
use Modules\Core\Models\Piste;
use Modules\Core\Models\Tiers;
use Modules\Core\Models\TypeActivite;
use Modules\Core\Models\Utilisateur;
use Modules\Suivi\Models\ActionSuivi;
use Modules\Suivi\Models\AffectationCompte;
use Modules\Suivi\Models\SpectrePiste;
use Tests\Support\CreeLesRoles;
use Tests\TestCase;

/**
 * QA-L7d — PREUVE HTTP des trois operations de suivi livrees par L7d :
 * tableauDeBordCommercialSuivi (EF-12.1), tableauDeBordEquipeSuivi (EF-12.2)
 * et consulterIndicateursCommerciaux (EF-12.4).
 *
 * La quatrieme operation du tag, tableauDeBordGroupeSuivi, est DEJA prouvee
 * par tests/Feature/Suivi/TableauDeBordGroupeTest.php et n'est pas retouchee.
 *
 * LE JOUR DE REFERENCE EST FIGE AU MERCREDI DE LA SEMAINE COURANTE : les
 * trois compteurs d'actions et le compteur d'activites sont definis par
 * rapport a la semaine ISO 8601 (lundi a dimanche), et un test lance un
 * lundi ou un dimanche mesurerait autre chose sans le dire.
 */
class TableauxDeBordSuiviHttpTest extends TestCase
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

        $this->travelTo(Carbon::now()->startOfWeek(Carbon::MONDAY)->addDays(2)->setTime(10, 0));

        $this->groupe = Groupe::factory()->create();
        $this->filialeA = Filiale::factory()->for($this->groupe)->create();
        $this->filialeB = Filiale::factory()->for($this->groupe)->create();

        foreach ([$this->filialeA, $this->filialeB] as $filiale) {
            ModuleFiliale::query()->create(['filiale_id' => $filiale->getKey(), 'module' => 'suivi', 'actif' => true]);
        }
    }

    private function requeteAvec(Utilisateur $utilisateur, ?int $filialeContexte = null): static
    {
        Auth::forgetGuards();

        $requete = $this->withHeader('Authorization', 'Bearer '.$utilisateur->createToken('api')->plainTextToken);

        if ($filialeContexte !== null) {
            $requete = $requete->withHeader('X-Filiale-Id', (string) $filialeContexte);
        }

        return $requete;
    }

    private function utilisateur(Filiale $filiale, string $role, ?Equipe $equipe = null): Utilisateur
    {
        $utilisateur = Utilisateur::factory()->for($filiale, 'filiale')->create([
            'equipe_id' => $equipe?->getKey(),
        ]);
        $utilisateur->assignRole($role);

        return $utilisateur;
    }

    private function dirigeantDe(Filiale ...$filiales): Utilisateur
    {
        $admin = Utilisateur::factory()->compteGroupe()->create();
        $dirigeant = Utilisateur::factory()->compteGroupe()->create();
        $dirigeant->assignRole('dirigeant_groupe');

        foreach ($filiales as $filiale) {
            PerimetreSupervision::query()->create([
                'utilisateur_id' => $dirigeant->getKey(),
                'filiale_id' => $filiale->getKey(),
                'attribue_par' => $admin->getKey(),
                'attribue_at' => now(),
            ]);
        }

        return $dirigeant;
    }

    /**
     * @param  callable(): mixed  $appel
     * @return list<string>
     */
    private function requetesSqlDe(callable $appel): array
    {
        DB::flushQueryLog();
        DB::enableQueryLog();

        $appel();

        $journal = DB::getQueryLog();
        DB::disableQueryLog();
        DB::flushQueryLog();

        return array_map(static fn (array $ligne): string => (string) $ligne['query'], $journal);
    }

    /**
     * @param  list<array<string, mixed>>  $activitesParCommercial
     * @return array<int, array<string, mixed>>
     */
    private function parCommercialId(array $activitesParCommercial): array
    {
        $parId = [];

        foreach ($activitesParCommercial as $ligne) {
            $parId[(int) $ligne['commercial']['id']] = $ligne;
        }

        return $parId;
    }

    private function insererPistes(Filiale $filiale, Tiers $tiers, Utilisateur $porteur, int $nombre, string $statut = 'en_cours'): void
    {
        $lignes = [];

        for ($i = 0; $i < $nombre; $i++) {
            $lignes[] = [
                'filiale_id' => $filiale->getKey(),
                'tiers_id' => $tiers->getKey(),
                'intitule' => 'Piste en masse '.$i,
                'statut' => $statut,
                'concurrence' => 'inconnu',
                'porteur_id' => $porteur->getKey(),
                'archive' => false,
                'created_at' => now(),
                'updated_at' => now(),
            ];
        }

        foreach (array_chunk($lignes, 100) as $paquet) {
            DB::table('core_piste')->insert($paquet);
        }
    }

    // ==================================================================
    // GET /suivi/tableaux-de-bord/commercial
    // ==================================================================

    public function test_commercial_rend_la_forme_publiee_et_les_grandeurs_attendues(): void
    {
        $alice = $this->utilisateur($this->filialeA, 'commercial');
        $tiers = Tiers::factory()->for($this->filialeA, 'filiale')->create();
        $type = TypeActivite::factory()->for($this->filialeA, 'filiale')->create();

        Piste::factory()->for($this->filialeA, 'filiale')->for($tiers, 'tiers')->for($alice, 'porteur')->count(2)->create(['statut' => 'qualification']);
        $pisteGagnee = Piste::factory()->for($this->filialeA, 'filiale')->for($tiers, 'tiers')->for($alice, 'porteur')->create(['statut' => 'gagnee']);
        // Piste ARCHIVEE : exclue (RG-22).
        Piste::factory()->for($this->filialeA, 'filiale')->for($tiers, 'tiers')->for($alice, 'porteur')->create(['statut' => 'en_cours', 'archive' => true]);

        // Actions : une en retard (hier), une du jour, une realisee (jamais comptee).
        ActionSuivi::factory()->for($this->filialeA, 'filiale')->for($pisteGagnee, 'piste')->create([
            'responsable_id' => $alice->getKey(), 'statut' => 'a_faire', 'echeance' => now()->subDay()->toDateString(),
        ]);
        ActionSuivi::factory()->for($this->filialeA, 'filiale')->for($pisteGagnee, 'piste')->create([
            'responsable_id' => $alice->getKey(), 'statut' => 'en_cours', 'echeance' => now()->toDateString(),
        ]);
        ActionSuivi::factory()->for($this->filialeA, 'filiale')->for($pisteGagnee, 'piste')->create([
            'responsable_id' => $alice->getKey(), 'statut' => 'realisee', 'echeance' => now()->subDay()->toDateString(),
        ]);

        Activite::factory()->for($this->filialeA, 'filiale')->for($type, 'typeActivite')->create([
            'auteur_id' => $alice->getKey(), 'date_heure' => now(),
        ]);
        Activite::factory()->for($this->filialeA, 'filiale')->for($type, 'typeActivite')->create([
            'auteur_id' => $alice->getKey(), 'date_heure' => now()->subWeeks(2),
        ]);

        Devis::factory()->for($this->filialeA, 'filiale')->for($pisteGagnee, 'piste')->emis()->create(['total_ht' => 3_000_000]);
        Devis::factory()->for($this->filialeA, 'filiale')->for($pisteGagnee, 'piste')->create(['statut' => 'brouillon', 'total_ht' => 9_000_000]);

        $reponse = $this->requeteAvec($alice)->getJson('/api/v1/suivi/tableaux-de-bord/commercial');

        $reponse->assertOk();
        $reponse->assertJsonPath('commercial.id', $alice->getKey());
        $reponse->assertJsonPath('commercial.nom', $alice->nom);
        $reponse->assertJsonPath('filiale.id', $this->filialeA->getKey());
        $reponse->assertJsonPath('filiale.code', $this->filialeA->code);
        $reponse->assertJsonPath('filiale.devise', 'XOF');
        $reponse->assertJsonPath('periode.du', null);
        $reponse->assertJsonPath('periode.au', null);
        $reponse->assertJsonPath('periode.jour_de_reference', now()->toDateString());
        $reponse->assertJsonPath('pistes_total', 3);
        $reponse->assertJsonPath('actions.en_retard', 1);
        $reponse->assertJsonPath('actions.du_jour', 1);
        $reponse->assertJsonPath('actions.de_la_semaine', 2);
        $reponse->assertJsonPath('activites_de_la_semaine', 1);
        $reponse->assertJsonPath('montant_devis_en_cours', 3_000_000);
        $reponse->assertJsonPath('comptes_non_travailles', 0);

        $this->assertSame(
            ['commercial', 'filiale', 'periode', 'pistes_par_statut', 'pistes_total', 'actions', 'activites_de_la_semaine', 'montant_devis_en_cours', 'comptes_non_travailles', 'mes_pistes_recentes'],
            array_keys($reponse->json())
        );

        $parStatut = array_column($reponse->json('pistes_par_statut'), 'nombre', 'statut');
        ksort($parStatut);
        $this->assertSame(['gagnee' => 1, 'qualification' => 2], $parStatut);
        // Un statut sans piste est ABSENT, il n'est pas rendu a zero.
        $this->assertArrayNotHasKey('negociation', $parStatut);

        // mes_pistes_recentes : la piste gagnee porte le devis emis (non
        // brouillon, le plus recemment cree) -> montant_devis_courant =
        // 3 000 000, jamais 9 000 000 (le brouillon est exclu, ARB-L7-12).
        $lignesPistes = $reponse->json('mes_pistes_recentes');
        $this->assertCount(3, $lignesPistes);
        $correspondantes = array_values(array_filter($lignesPistes, fn (array $ligne): bool => $ligne['id'] === $pisteGagnee->getKey()));
        $ligneGagnee = $correspondantes[0] ?? null;
        $this->assertNotNull($ligneGagnee);
        $this->assertSame($pisteGagnee->intitule, $ligneGagnee['intitule']);
        $this->assertSame($tiers->getKey(), $ligneGagnee['tiers']['id']);
        $this->assertSame($tiers->raison_sociale, $ligneGagnee['tiers']['raison_sociale']);
        $this->assertSame('gagnee', $ligneGagnee['statut']);
        $this->assertSame(3_000_000, $ligneGagnee['montant_devis_courant']);
        $this->assertIsInt($ligneGagnee['montant_devis_courant']);
    }

    public function test_commercial_sans_aucune_piste_rend_200_et_des_compteurs_a_zero(): void
    {
        $alice = $this->utilisateur($this->filialeA, 'commercial');

        $reponse = $this->requeteAvec($alice)->getJson('/api/v1/suivi/tableaux-de-bord/commercial');

        $reponse->assertOk();
        $reponse->assertJsonPath('pistes_par_statut', []);
        $reponse->assertJsonPath('pistes_total', 0);
        $reponse->assertJsonPath('actions.en_retard', 0);
        $reponse->assertJsonPath('montant_devis_en_cours', 0);
        $reponse->assertJsonPath('comptes_non_travailles', 0);
        $reponse->assertJsonPath('mes_pistes_recentes', []);
    }

    /**
     * ARB-L7-12 — une piste SANS AUCUN devis non brouillon rend
     * montant_devis_courant = null (« Pas de devis » cote client), JAMAIS 0.
     */
    public function test_piste_sans_devis_rend_montant_devis_courant_null(): void
    {
        $alice = $this->utilisateur($this->filialeA, 'commercial');
        $tiers = Tiers::factory()->for($this->filialeA, 'filiale')->create();
        $piste = Piste::factory()->for($this->filialeA, 'filiale')->for($tiers, 'tiers')->for($alice, 'porteur')->create(['statut' => 'qualification']);
        // Un brouillon seul ne compte pas comme un devis courant.
        Devis::factory()->for($this->filialeA, 'filiale')->for($piste, 'piste')->create(['statut' => 'brouillon', 'total_ht' => 5_000_000]);

        $reponse = $this->requeteAvec($alice)->getJson('/api/v1/suivi/tableaux-de-bord/commercial');

        $reponse->assertOk();
        $lignesPistes = $reponse->json('mes_pistes_recentes');
        $correspondantes = array_values(array_filter($lignesPistes, fn (array $l): bool => $l['id'] === $piste->getKey()));
        $ligne = $correspondantes[0] ?? null;
        $this->assertNotNull($ligne);
        $this->assertNull($ligne['montant_devis_courant']);
    }

    /**
     * ARB-L7-12 — mes_pistes_recentes est BORNE A CINQ LIGNES meme quand le
     * commercial en porte davantage.
     */
    public function test_mes_pistes_recentes_est_bornee_a_cinq_lignes(): void
    {
        $alice = $this->utilisateur($this->filialeA, 'commercial');
        $tiers = Tiers::factory()->for($this->filialeA, 'filiale')->create();

        $this->insererPistes($this->filialeA, $tiers, $alice, 8, 'qualification');

        $reponse = $this->requeteAvec($alice)->getJson('/api/v1/suivi/tableaux-de-bord/commercial');

        $reponse->assertOk();
        $this->assertCount(5, $reponse->json('mes_pistes_recentes'));
        $reponse->assertJsonPath('pistes_total', 8);
    }

    /**
     * ARB-L7-11 — self-scope STRICT : comptes_non_travailles ne reflete QUE
     * le portefeuille du commercial sujet, jamais celui d'un pair, meme dans
     * la MEME filiale.
     */
    public function test_comptes_non_travailles_ne_fuit_jamais_vers_un_pair(): void
    {
        $alice = $this->utilisateur($this->filialeA, 'commercial');
        $bob = $this->utilisateur($this->filialeA, 'commercial');

        $tiersAlice = Tiers::factory()->for($this->filialeA, 'filiale')->create();
        AffectationCompte::factory()->for($this->filialeA, 'filiale')->for($tiersAlice, 'tiers')->create([
            'commercial_id' => $alice->getKey(),
            'statut' => 'affectee',
        ]);
        // Aucune activite sur ce tiers -> compte NON TRAVAILLE pour Alice.

        // RG-27 : un seul titulaire ACTIF par tiers (index unique partiel) —
        // les deux comptes de Bob portent donc deux tiers DISTINCTS.
        $tiersBobUn = Tiers::factory()->for($this->filialeA, 'filiale')->create();
        AffectationCompte::factory()->for($this->filialeA, 'filiale')->for($tiersBobUn, 'tiers')->create([
            'commercial_id' => $bob->getKey(),
            'statut' => 'affectee',
        ]);
        $tiersBobDeux = Tiers::factory()->for($this->filialeA, 'filiale')->create();
        AffectationCompte::factory()->for($this->filialeA, 'filiale')->for($tiersBobDeux, 'tiers')->create([
            'commercial_id' => $bob->getKey(),
            'statut' => 'affectee',
        ]);
        // Aucune activite non plus sur les deux comptes de Bob : 2 non travailles pour lui, 1 pour Alice.

        $reponseAlice = $this->requeteAvec($alice)->getJson('/api/v1/suivi/tableaux-de-bord/commercial');
        $reponseBob = $this->requeteAvec($bob)->getJson('/api/v1/suivi/tableaux-de-bord/commercial');

        $reponseAlice->assertOk();
        $reponseAlice->assertJsonPath('comptes_non_travailles', 1);

        $reponseBob->assertOk();
        $reponseBob->assertJsonPath('comptes_non_travailles', 2);
    }

    /**
     * ARB-L7-11 — le delai est LU DANS LE PARAMETRE DE LA FILIALE (RG-28),
     * jamais code en dur : une activite vieille de 20 jours est NON
     * TRAVAILLEE sous le defaut (15 jours) mais TRAVAILLEE si la filiale
     * porte le delai a 25 jours.
     */
    public function test_comptes_non_travailles_lit_le_parametre_de_filiale_et_non_une_valeur_codee_en_dur(): void
    {
        $this->app->bind(ResolveurParametreFiliale::class, fn () => new class implements ResolveurParametreFiliale
        {
            public function delaiModificationActiviteHeures(int $filialeId): int
            {
                return 48;
            }

            public function validationConversionActive(int $filialeId): bool
            {
                return true;
            }

            public function delaiCompteNonTravailleJours(int $filialeId): int
            {
                return 25;
            }

            public function dureeComptabilisationMois(int $filialeId): int
            {
                return 12;
            }

            public function seuilEcartHypothesePct(int $filialeId): string
            {
                return '10';
            }

            public function seuilEcartAlertePct(int $filialeId): string
            {
                return '10';
            }

            public function delaiScorePerimeJours(int $filialeId): int
            {
                return 30;
            }

            public function delaiPisteDormanteJours(int $filialeId): int
            {
                return 30;
            }

            public function delaiRelanceAvantEcheanceJours(int $filialeId): int
            {
                return 3;
            }

            public function delaiClientAncienMois(int $filialeId): int
            {
                return 24;
            }

            public function lignesLibresAutorisees(int $filialeId): bool
            {
                return true;
            }

            public function seuilValidationDevisNiveau1(int $filialeId): ?int
            {
                return null;
            }

            public function seuilValidationDevisNiveau2(int $filialeId): ?int
            {
                return null;
            }
        });

        $alice = $this->utilisateur($this->filialeA, 'commercial');
        $tiers = Tiers::factory()->for($this->filialeA, 'filiale')->create();
        AffectationCompte::factory()->for($this->filialeA, 'filiale')->for($tiers, 'tiers')->create([
            'commercial_id' => $alice->getKey(),
            'statut' => 'affectee',
        ]);
        Activite::factory()->for($this->filialeA, 'filiale')->for($tiers, 'tiers')->create(['date_heure' => now()->subDays(20)]);

        $reponse = $this->requeteAvec($alice)->getJson('/api/v1/suivi/tableaux-de-bord/commercial');

        $reponse->assertOk();
        // Sous le DEFAUT (15 jours), une activite vieille de 20 jours
        // rendrait le compte NON TRAVAILLE (count=1, docs/schema-donnees.md
        // ligne 157). Avec le delai de CETTE filiale pose a 25 jours, la
        // MEME activite de 20 jours est encore DANS la fenetre : le compte
        // reste TRAVAILLE (count=0). Une valeur codee en dur a 15 aurait
        // produit 1 ici ; ce test echoue si le parametre n'est pas lu.
        $reponse->assertJsonPath('comptes_non_travailles', 0);
    }

    public function test_commercial_ne_compte_jamais_les_pistes_dune_autre_filiale(): void
    {
        $alice = $this->utilisateur($this->filialeA, 'commercial');
        $tiersA = Tiers::factory()->for($this->filialeA, 'filiale')->create();
        $tiersB = Tiers::factory()->for($this->filialeB, 'filiale')->create();

        Piste::factory()->for($this->filialeA, 'filiale')->for($tiersA, 'tiers')->for($alice, 'porteur')->create(['statut' => 'en_cours']);
        // MEME porteur, AUTRE filiale : seule la filiale de contexte doit compter.
        $this->insererPistes($this->filialeB, $tiersB, $alice, 7);

        $reponse = $this->requeteAvec($alice)->getJson('/api/v1/suivi/tableaux-de-bord/commercial');

        $reponse->assertOk();
        $reponse->assertJsonPath('pistes_total', 1);
        $reponse->assertJsonPath('filiale.id', $this->filialeA->getKey());
    }

    public function test_commercial_qui_designe_un_collegue_recoit_403(): void
    {
        $alice = $this->utilisateur($this->filialeA, 'commercial');
        $bob = $this->utilisateur($this->filialeA, 'commercial');

        $reponse = $this->requeteAvec($alice)
            ->getJson('/api/v1/suivi/tableaux-de-bord/commercial?commercial_id='.$bob->getKey());

        $reponse->assertStatus(403);
    }

    public function test_commercial_id_inexistant_rend_403_et_non_404_pour_ne_pas_etre_un_oracle_de_comptes(): void
    {
        $alice = $this->utilisateur($this->filialeA, 'commercial');

        $this->requeteAvec($alice)
            ->getJson('/api/v1/suivi/tableaux-de-bord/commercial?commercial_id=987654')
            ->assertStatus(403);
    }

    public function test_dg_filiale_sur_un_commercial_dune_autre_filiale_recoit_403(): void
    {
        $dg = $this->utilisateur($this->filialeA, 'dg_filiale');
        $etranger = $this->utilisateur($this->filialeB, 'commercial');

        $this->requeteAvec($dg)
            ->getJson('/api/v1/suivi/tableaux-de-bord/commercial?commercial_id='.$etranger->getKey())
            ->assertStatus(403);
    }

    public function test_responsable_commercial_voit_le_tableau_dun_membre_de_son_equipe(): void
    {
        $equipe = Equipe::factory()->for($this->filialeA, 'filiale')->create();
        $responsable = $this->utilisateur($this->filialeA, 'responsable_commercial', $equipe);
        $membre = $this->utilisateur($this->filialeA, 'commercial', $equipe);

        $reponse = $this->requeteAvec($responsable)
            ->getJson('/api/v1/suivi/tableaux-de-bord/commercial?commercial_id='.$membre->getKey());

        $reponse->assertOk();
        $reponse->assertJsonPath('commercial.id', $membre->getKey());
    }

    public function test_admin_groupe_avec_en_tete_valide_recoit_403(): void
    {
        $admin = Utilisateur::factory()->compteGroupe()->create();
        $admin->assignRole('admin_groupe');

        $this->requeteAvec($admin, $this->filialeA->getKey())
            ->getJson('/api/v1/suivi/tableaux-de-bord/commercial')
            ->assertStatus(403);
    }

    public function test_admin_groupe_sans_en_tete_recoit_404_par_le_middleware_de_module(): void
    {
        $admin = Utilisateur::factory()->compteGroupe()->create();
        $admin->assignRole('admin_groupe');

        $this->requeteAvec($admin)
            ->getJson('/api/v1/suivi/tableaux-de-bord/commercial')
            ->assertStatus(404);
    }

    public function test_module_suivi_inactif_rend_404_et_jamais_403(): void
    {
        $filialeSansSuivi = Filiale::factory()->for($this->groupe)->create();
        $alice = $this->utilisateur($filialeSansSuivi, 'commercial');

        $this->requeteAvec($alice)
            ->getJson('/api/v1/suivi/tableaux-de-bord/commercial')
            ->assertStatus(404);
    }

    public function test_x_filiale_id_hors_perimetre_rend_403(): void
    {
        $dirigeant = $this->dirigeantDe($this->filialeA);
        $horsPerimetre = $this->filialeB;

        $this->requeteAvec($dirigeant, $horsPerimetre->getKey())
            ->getJson('/api/v1/suivi/tableaux-de-bord/commercial')
            ->assertStatus(403);
    }

    public function test_commercial_du_posterieur_a_au_rend_422_sans_code(): void
    {
        $alice = $this->utilisateur($this->filialeA, 'commercial');

        $reponse = $this->requeteAvec($alice)
            ->getJson('/api/v1/suivi/tableaux-de-bord/commercial?du=2026-09-30&au=2026-09-01');

        $reponse->assertStatus(422);
        $reponse->assertJsonStructure(['message', 'errors']);
        $reponse->assertJsonMissingPath('code');
    }

    public function test_commercial_id_non_entier_rend_422(): void
    {
        $alice = $this->utilisateur($this->filialeA, 'commercial');

        $this->requeteAvec($alice)
            ->getJson('/api/v1/suivi/tableaux-de-bord/commercial?commercial_id=abc')
            ->assertStatus(422);
    }

    public function test_commercial_sans_jeton_rend_401(): void
    {
        $this->getJson('/api/v1/suivi/tableaux-de-bord/commercial')->assertStatus(401);
    }

    public function test_commercial_nombre_de_requetes_identique_entre_petit_et_grand_volume(): void
    {
        $petit = $this->utilisateur($this->filialeA, 'commercial');
        $grand = $this->utilisateur($this->filialeA, 'commercial');
        $tiers = Tiers::factory()->for($this->filialeA, 'filiale')->create();

        $this->insererPistes($this->filialeA, $tiers, $petit, 5);
        $this->insererPistes($this->filialeA, $tiers, $grand, 500);

        // CHAUFFE HORS MESURE : le cache de permissions spatie se remplit a
        // la PREMIERE verification de role du processus. Sans elle, la
        // mesure compterait cette asymetrie de cache et non un N+1.
        $this->requeteAvec($petit)->getJson('/api/v1/suivi/tableaux-de-bord/commercial')->assertOk();
        $this->requeteAvec($grand)->getJson('/api/v1/suivi/tableaux-de-bord/commercial')->assertOk();

        $requetesPetit = $this->requetesSqlDe(function () use ($petit): void {
            $this->requeteAvec($petit)->getJson('/api/v1/suivi/tableaux-de-bord/commercial')->assertOk();
        });
        $requetesGrand = $this->requetesSqlDe(function () use ($grand): void {
            $this->requeteAvec($grand)->getJson('/api/v1/suivi/tableaux-de-bord/commercial')->assertOk();
        });

        fwrite(STDERR, sprintf(
            "\n[ET-P03] GET /suivi/tableaux-de-bord/commercial -- 5 pistes : %d requetes -- 500 pistes : %d requetes\n",
            count($requetesPetit),
            count($requetesGrand)
        ));

        $this->assertSame(
            count($requetesPetit),
            count($requetesGrand),
            'ET-P03 : 5 pistes -> '.count($requetesPetit).' requetes, 500 pistes -> '.count($requetesGrand)
        );
        $this->assertLessThanOrEqual(20, count($requetesGrand), 'seuil ARCHI-L7 requetes_max_tableau_de_bord = 20');
    }

    // ==================================================================
    // GET /suivi/tableaux-de-bord/equipe
    // ==================================================================

    public function test_equipe_rend_la_forme_publiee_et_les_grandeurs_attendues(): void
    {
        $equipe = Equipe::factory()->for($this->filialeA, 'filiale')->create();
        $responsable = $this->utilisateur($this->filialeA, 'responsable_commercial', $equipe);
        $membre = $this->utilisateur($this->filialeA, 'commercial', $equipe);
        $horsEquipe = $this->utilisateur($this->filialeA, 'commercial');

        $tiers = Tiers::factory()->for($this->filialeA, 'filiale')->create();
        $type = TypeActivite::factory()->for($this->filialeA, 'filiale')->create(['libelle' => 'Rendez-vous']);

        Activite::factory()->for($this->filialeA, 'filiale')->for($type, 'typeActivite')->count(2)->create([
            'auteur_id' => $membre->getKey(), 'date_heure' => now(),
        ]);
        Activite::factory()->for($this->filialeA, 'filiale')->for($type, 'typeActivite')->create([
            'auteur_id' => $horsEquipe->getKey(), 'date_heure' => now(),
        ]);

        $piste = Piste::factory()->for($this->filialeA, 'filiale')->for($tiers, 'tiers')->for($membre, 'porteur')->create(['statut' => 'en_cours']);
        Devis::factory()->for($this->filialeA, 'filiale')->for($piste, 'piste')->emis()->create(['total_ht' => 4_000_000]);

        $dormante = Piste::factory()->for($this->filialeA, 'filiale')->for($tiers, 'tiers')->for($membre, 'porteur')->create(['statut' => 'negociation']);
        $dormante->forceFill(['created_at' => now()->subDays(90)])->save();

        $reponse = $this->requeteAvec($responsable)->getJson('/api/v1/suivi/tableaux-de-bord/equipe');

        $reponse->assertOk();
        $this->assertSame(
            [
                'equipe', 'filiale', 'periode', 'activites_par_commercial', 'activites_total', 'devis_emis', 'pistes_dormantes',
                'pistes_par_statut', 'actions_en_retard', 'comptes_non_travailles', 'comptes_non_travailles_liste', 'conversions_en_attente',
                // ADDENDUM (mission BI dirigeant_groupe, 14/10/2026).
                'nombre_equipes', 'pipeline_par_statut', 'pistes_a_fort_enjeu', 'actions_en_retard_semaine_precedente',
            ],
            array_keys($reponse->json())
        );
        $reponse->assertJsonPath('equipe.id', $equipe->getKey());
        $reponse->assertJsonPath('equipe.libelle', $equipe->libelle);
        $reponse->assertJsonPath('filiale.id', $this->filialeA->getKey());
        $reponse->assertJsonPath('activites_total', 2);
        $reponse->assertJsonPath('devis_emis.nombre', 1);
        $reponse->assertJsonPath('devis_emis.montant_total_ht', 4_000_000);
        $reponse->assertJsonPath('pistes_dormantes.nombre', 1);
        // RG-17 : le seuil est RENDU, sans quoi le nombre n'est pas explicable.
        $reponse->assertJsonPath('pistes_dormantes.seuil_jours', 30);

        $ids = array_column(array_column($reponse->json('activites_par_commercial'), 'commercial'), 'id');
        // BUG-L7-02 (retour utilisateur, 15/10/2026, voir
        // Modules\Suivi\Services\TableauDeBord::equipe() et
        // docs/decisions.md) : ce classement compte desormais SES SEULS
        // membres porteurs du role 'commercial' — jamais un commercial hors
        // equipe, ni le responsable_commercial qui l'encadre.
        $this->assertContains($membre->getKey(), $ids);
        $this->assertNotContains($responsable->getKey(), $ids);
        $this->assertNotContains($horsEquipe->getKey(), $ids);

        $rangMembre = (string) array_search($membre->getKey(), $ids, true);

        $reponse->assertJsonPath('activites_par_commercial.'.$rangMembre.'.total', 2);
        $reponse->assertJsonPath('activites_par_commercial.'.$rangMembre.'.par_type.0.type_activite.libelle', 'Rendez-vous');
        $reponse->assertJsonPath('activites_par_commercial.'.$rangMembre.'.par_type.0.nombre', 2);
    }

    public function test_equipe_pour_dg_filiale_sans_equipe_id_rend_equipe_null_et_toute_la_filiale(): void
    {
        $dg = $this->utilisateur($this->filialeA, 'dg_filiale');
        $equipe = Equipe::factory()->for($this->filialeA, 'filiale')->create();
        $membre = $this->utilisateur($this->filialeA, 'commercial', $equipe);

        $reponse = $this->requeteAvec($dg)->getJson('/api/v1/suivi/tableaux-de-bord/equipe');

        $reponse->assertOk();
        $reponse->assertJsonPath('equipe', null);
        $ids = array_column(array_column($reponse->json('activites_par_commercial'), 'commercial'), 'id');
        $this->assertContains($membre->getKey(), $ids);
        // BUG-L7-02 (15/10/2026) : le dg_filiale n'est pas un commercial au
        // sens de ce tableau, il n'y figure plus.
        $this->assertNotContains($dg->getKey(), $ids);
    }

    public function test_equipe_ne_compte_jamais_les_activites_dune_autre_filiale(): void
    {
        $dg = $this->utilisateur($this->filialeA, 'dg_filiale');
        $etranger = $this->utilisateur($this->filialeB, 'commercial');
        $type = TypeActivite::factory()->for($this->filialeB, 'filiale')->create();

        Activite::factory()->for($this->filialeB, 'filiale')->for($type, 'typeActivite')->count(4)->create([
            'auteur_id' => $etranger->getKey(), 'date_heure' => now(),
        ]);

        $reponse = $this->requeteAvec($dg)->getJson('/api/v1/suivi/tableaux-de-bord/equipe');

        $reponse->assertOk();
        $reponse->assertJsonPath('activites_total', 0);
        $ids = array_column(array_column($reponse->json('activites_par_commercial'), 'commercial'), 'id');
        $this->assertNotContains($etranger->getKey(), $ids);
    }

    public function test_equipe_id_hors_perimetre_rend_200_vide_et_jamais_403(): void
    {
        $dg = $this->utilisateur($this->filialeA, 'dg_filiale');
        $equipeAilleurs = Equipe::factory()->for($this->filialeB, 'filiale')->create();

        $reponse = $this->requeteAvec($dg)
            ->getJson('/api/v1/suivi/tableaux-de-bord/equipe?equipe_id='.$equipeAilleurs->getKey());

        $reponse->assertOk();
        $reponse->assertJsonPath('activites_par_commercial', []);
        $reponse->assertJsonPath('activites_total', 0);
        $reponse->assertJsonPath('devis_emis.nombre', 0);

        // ADDENDUM 12/10/2026 — un $membreIds VIDE rend des structures
        // vides COHERENTES pour TOUTES les grandeurs ajoutees, jamais une
        // erreur ni un champ absent.
        $reponse->assertJsonPath('pistes_par_statut', []);
        $reponse->assertJsonPath('actions_en_retard', 0);
        $reponse->assertJsonPath('comptes_non_travailles', 0);
        $reponse->assertJsonPath('comptes_non_travailles_liste', []);
        $reponse->assertJsonPath('conversions_en_attente', []);
        $reponse->assertJsonPath('pistes_dormantes.nombre', 0);
        $reponse->assertJsonPath('pistes_dormantes.liste', []);
    }

    public function test_equipe_refuse_un_commercial_en_403(): void
    {
        $alice = $this->utilisateur($this->filialeA, 'commercial');

        $this->requeteAvec($alice)->getJson('/api/v1/suivi/tableaux-de-bord/equipe')->assertStatus(403);
    }

    public function test_equipe_refuse_un_admin_groupe_en_403(): void
    {
        $admin = Utilisateur::factory()->compteGroupe()->create();
        $admin->assignRole('admin_groupe');

        $this->requeteAvec($admin, $this->filialeA->getKey())
            ->getJson('/api/v1/suivi/tableaux-de-bord/equipe')
            ->assertStatus(403);
    }

    public function test_equipe_module_inactif_rend_404(): void
    {
        $filialeSansSuivi = Filiale::factory()->for($this->groupe)->create();
        $dg = $this->utilisateur($filialeSansSuivi, 'dg_filiale');

        $this->requeteAvec($dg)->getJson('/api/v1/suivi/tableaux-de-bord/equipe')->assertStatus(404);
    }

    public function test_equipe_parametre_non_entier_rend_422(): void
    {
        $dg = $this->utilisateur($this->filialeA, 'dg_filiale');

        $this->requeteAvec($dg)
            ->getJson('/api/v1/suivi/tableaux-de-bord/equipe?equipe_id=abc')
            ->assertStatus(422);
    }

    public function test_equipe_nombre_de_requetes_identique_entre_trois_et_trente_membres(): void
    {
        $petiteEquipe = Equipe::factory()->for($this->filialeA, 'filiale')->create();
        $grandeEquipe = Equipe::factory()->for($this->filialeA, 'filiale')->create();
        $dg = $this->utilisateur($this->filialeA, 'dg_filiale');
        $type = TypeActivite::factory()->for($this->filialeA, 'filiale')->create();

        foreach (range(1, 3) as $ignore) {
            $membre = $this->utilisateur($this->filialeA, 'commercial', $petiteEquipe);
            Activite::factory()->for($this->filialeA, 'filiale')->for($type, 'typeActivite')->create([
                'auteur_id' => $membre->getKey(), 'date_heure' => now(),
            ]);
        }

        foreach (range(1, 30) as $ignore) {
            $membre = $this->utilisateur($this->filialeA, 'commercial', $grandeEquipe);
            Activite::factory()->for($this->filialeA, 'filiale')->for($type, 'typeActivite')->create([
                'auteur_id' => $membre->getKey(), 'date_heure' => now(),
            ]);
        }

        // CHAUFFE HORS MESURE du cache de permissions spatie.
        $this->requeteAvec($dg)->getJson('/api/v1/suivi/tableaux-de-bord/equipe?equipe_id='.$petiteEquipe->getKey())->assertOk();

        $requetesPetite = $this->requetesSqlDe(function () use ($dg, $petiteEquipe): void {
            $this->requeteAvec($dg)->getJson('/api/v1/suivi/tableaux-de-bord/equipe?equipe_id='.$petiteEquipe->getKey())->assertOk();
        });
        $requetesGrande = $this->requetesSqlDe(function () use ($dg, $grandeEquipe): void {
            $this->requeteAvec($dg)->getJson('/api/v1/suivi/tableaux-de-bord/equipe?equipe_id='.$grandeEquipe->getKey())->assertOk();
        });

        fwrite(STDERR, sprintf(
            "\n[ET-P03] GET /suivi/tableaux-de-bord/equipe -- 3 membres : %d requetes -- 30 membres : %d requetes\n",
            count($requetesPetite),
            count($requetesGrande)
        ));

        $this->assertSame(
            count($requetesPetite),
            count($requetesGrande),
            '3 membres -> '.count($requetesPetite).' requetes, 30 membres -> '.count($requetesGrande)
        );
    }

    // ==================================================================
    // GET /suivi/tableaux-de-bord/equipe — ADDENDUM 12/10/2026 (ecart
    // maquette « Tableau de bord de l'equipe »)
    // ==================================================================

    /**
     * pistes_par_statut (racine) AGREGE TOUS LES MEMBRES, et
     * activites_par_commercial[*].pistes_actives EN EST LA VENTILATION : une
     * piste 'gagnee' NE compte PAS dans pistes_actives (statut terminal).
     */
    public function test_equipe_pistes_par_statut_et_pistes_actives_par_commercial(): void
    {
        $equipe = Equipe::factory()->for($this->filialeA, 'filiale')->create();
        $responsable = $this->utilisateur($this->filialeA, 'responsable_commercial', $equipe);
        $membre = $this->utilisateur($this->filialeA, 'commercial', $equipe);
        $tiers = Tiers::factory()->for($this->filialeA, 'filiale')->create();

        Piste::factory()->for($this->filialeA, 'filiale')->for($tiers, 'tiers')->for($membre, 'porteur')->count(2)->create(['statut' => 'qualification']);
        Piste::factory()->for($this->filialeA, 'filiale')->for($tiers, 'tiers')->for($membre, 'porteur')->create(['statut' => 'gagnee']);
        // BUG-L7-02 (15/10/2026) : porteur responsable_commercial, PLUS DANS
        // LE PERIMETRE DEPUIS LE FILTRE DE ROLE 'commercial' de equipe() —
        // cette piste n'entre plus ni dans pistes_par_statut (racine) ni
        // dans activites_par_commercial.
        Piste::factory()->for($this->filialeA, 'filiale')->for($tiers, 'tiers')->for($responsable, 'porteur')->create(['statut' => 'negociation']);

        $reponse = $this->requeteAvec($responsable)->getJson('/api/v1/suivi/tableaux-de-bord/equipe');

        $reponse->assertOk();
        $parStatut = array_column($reponse->json('pistes_par_statut'), 'nombre', 'statut');
        ksort($parStatut);
        $this->assertSame(['gagnee' => 1, 'qualification' => 2], $parStatut);

        $lignes = $this->parCommercialId($reponse->json('activites_par_commercial'));
        // membre : 2 qualification + 1 gagnee -> pistes_actives = 2 (la gagnee, terminale, est exclue).
        $this->assertSame(2, $lignes[$membre->getKey()]['pistes_actives']);
        // responsable : plus de ligne du tout dans ce classement (BUG-L7-02).
        $this->assertArrayNotHasKey($responsable->getKey(), $lignes);
    }

    /**
     * actions_en_retard (racine) = somme des actions_en_retard par
     * commercial ; MEME DEFINITION RG-12 que les trois autres lecteurs du
     * module (ActionSuivi::STATUTS_OUVERTS, echeance < aujourd'hui).
     */
    public function test_equipe_actions_en_retard_total_et_par_commercial(): void
    {
        $equipe = Equipe::factory()->for($this->filialeA, 'filiale')->create();
        $responsable = $this->utilisateur($this->filialeA, 'responsable_commercial', $equipe);
        $membre = $this->utilisateur($this->filialeA, 'commercial', $equipe);

        ActionSuivi::factory()->for($this->filialeA, 'filiale')->create([
            'responsable_id' => $membre->getKey(), 'statut' => 'a_faire', 'echeance' => now()->subDay()->toDateString(),
        ]);
        ActionSuivi::factory()->for($this->filialeA, 'filiale')->create([
            'responsable_id' => $membre->getKey(), 'statut' => 'en_cours', 'echeance' => now()->subDays(2)->toDateString(),
        ]);
        // Ni en retard (echeance future) ni comptee pour le responsable.
        ActionSuivi::factory()->for($this->filialeA, 'filiale')->create([
            'responsable_id' => $responsable->getKey(), 'statut' => 'a_faire', 'echeance' => now()->addDay()->toDateString(),
        ]);
        // Realisee : jamais en retard, meme avec une echeance passee (RG-12).
        ActionSuivi::factory()->for($this->filialeA, 'filiale')->create([
            'responsable_id' => $membre->getKey(), 'statut' => 'realisee', 'echeance' => now()->subDay()->toDateString(),
        ]);

        $reponse = $this->requeteAvec($responsable)->getJson('/api/v1/suivi/tableaux-de-bord/equipe');

        $reponse->assertOk();
        $reponse->assertJsonPath('actions_en_retard', 2);

        $lignes = $this->parCommercialId($reponse->json('activites_par_commercial'));
        $this->assertSame(2, $lignes[$membre->getKey()]['actions_en_retard']);
        // BUG-L7-02 (15/10/2026) : le responsable_commercial n'a plus de
        // ligne dans ce classement (il n'est pas 'commercial').
        $this->assertArrayNotHasKey($responsable->getKey(), $lignes);
    }

    /**
     * portefeuille et comptes_non_travailles REUTILISENT Suivi\Services\
     * ChargePortefeuille::pourCommerciaux(), MEME SERVICE QUE API-L3 et QUE
     * TableauBordCommercialSuivi.comptes_non_travailles : comptes_non_travailles
     * (racine) est la SOMME de ce que ce meme appel rend par membre.
     */
    public function test_equipe_portefeuille_et_comptes_non_travailles_viennent_de_charge_portefeuille(): void
    {
        $equipe = Equipe::factory()->for($this->filialeA, 'filiale')->create();
        $responsable = $this->utilisateur($this->filialeA, 'responsable_commercial', $equipe);
        $membre = $this->utilisateur($this->filialeA, 'commercial', $equipe);

        $tiersTravaille = Tiers::factory()->for($this->filialeA, 'filiale')->create();
        AffectationCompte::factory()->for($this->filialeA, 'filiale')->for($tiersTravaille, 'tiers')->create([
            'commercial_id' => $membre->getKey(), 'statut' => 'affectee',
        ]);
        Activite::factory()->for($this->filialeA, 'filiale')->for($tiersTravaille, 'tiers')->create(['date_heure' => now()]);

        $tiersNonTravaille = Tiers::factory()->for($this->filialeA, 'filiale')->create();
        AffectationCompte::factory()->for($this->filialeA, 'filiale')->for($tiersNonTravaille, 'tiers')->create([
            'commercial_id' => $membre->getKey(), 'statut' => 'affectee',
        ]);
        // Aucune activite sur ce second tiers -> NON TRAVAILLE.

        $reponse = $this->requeteAvec($responsable)->getJson('/api/v1/suivi/tableaux-de-bord/equipe');

        $reponse->assertOk();
        $reponse->assertJsonPath('comptes_non_travailles', 1);

        $lignes = $this->parCommercialId($reponse->json('activites_par_commercial'));
        $this->assertSame(2, $lignes[$membre->getKey()]['portefeuille']);
        // BUG-L7-02 (15/10/2026) : le responsable_commercial n'a plus de
        // ligne dans ce classement (il n'est pas 'commercial').
        $this->assertArrayNotHasKey($responsable->getKey(), $lignes);
    }

    /**
     * devis_emis (racine, INCHANGE) reste le total equipe ; chaque ligne
     * d'activites_par_commercial porte EN PLUS SA PROPRE ventilation, et la
     * somme des ventilations egale le total racine.
     */
    public function test_equipe_devis_emis_est_ventile_par_commercial_et_somme_au_total_racine(): void
    {
        $equipe = Equipe::factory()->for($this->filialeA, 'filiale')->create();
        $responsable = $this->utilisateur($this->filialeA, 'responsable_commercial', $equipe);
        $membre = $this->utilisateur($this->filialeA, 'commercial', $equipe);
        $tiers = Tiers::factory()->for($this->filialeA, 'filiale')->create();

        $pisteMembre = Piste::factory()->for($this->filialeA, 'filiale')->for($tiers, 'tiers')->for($membre, 'porteur')->create(['statut' => 'en_cours']);
        Devis::factory()->for($this->filialeA, 'filiale')->for($pisteMembre, 'piste')->emis()->create(['total_ht' => 4_000_000]);

        $pisteResponsable = Piste::factory()->for($this->filialeA, 'filiale')->for($tiers, 'tiers')->for($responsable, 'porteur')->create(['statut' => 'en_cours']);
        Devis::factory()->for($this->filialeA, 'filiale')->for($pisteResponsable, 'piste')->emis()->create(['total_ht' => 1_000_000]);

        $reponse = $this->requeteAvec($responsable)->getJson('/api/v1/suivi/tableaux-de-bord/equipe');

        $reponse->assertOk();
        // BUG-L7-02 (15/10/2026) : le devis du responsable_commercial (non
        // commercial au sens de ce role) n'entre plus dans ce total.
        $reponse->assertJsonPath('devis_emis.nombre', 1);
        $reponse->assertJsonPath('devis_emis.montant_total_ht', 4_000_000);

        $lignes = $this->parCommercialId($reponse->json('activites_par_commercial'));
        $this->assertSame(['nombre' => 1, 'montant_total_ht' => 4_000_000], $lignes[$membre->getKey()]['devis_emis']);
        $this->assertArrayNotHasKey($responsable->getKey(), $lignes);
    }

    /**
     * pistes_dormantes.liste COMPLETE ARB-L7-04 (nombre, inchange), BORNEE A
     * CINQ LIGNES, TRIEE DES PLUS DORMANTES AUX MOINS DORMANTES — une piste
     * SANS AUCUNE activite passe EN TETE.
     */
    public function test_equipe_pistes_dormantes_liste_bornee_a_cinq_et_triee(): void
    {
        $equipe = Equipe::factory()->for($this->filialeA, 'filiale')->create();
        $responsable = $this->utilisateur($this->filialeA, 'responsable_commercial', $equipe);
        $membre = $this->utilisateur($this->filialeA, 'commercial', $equipe);
        $tiers = Tiers::factory()->for($this->filialeA, 'filiale')->create();

        // Sans aucune activite, creee il y a 90 jours -> dormante, EN TETE.
        $sansActivite = Piste::factory()->for($this->filialeA, 'filiale')->for($tiers, 'tiers')->for($membre, 'porteur')->create(['statut' => 'en_cours']);
        $sansActivite->forceFill(['created_at' => now()->subDays(90)])->save();

        // Derniere activite vieille de 40 jours -> dormante, APRES la precedente.
        $avecActiviteAncienne = Piste::factory()->for($this->filialeA, 'filiale')->for($tiers, 'tiers')->for($membre, 'porteur')->create(['statut' => 'negociation']);
        Activite::factory()->for($this->filialeA, 'filiale')->for($tiers, 'tiers')->create(['piste_id' => $avecActiviteAncienne->getKey(), 'date_heure' => now()->subDays(40)]);

        // Six autres dormantes supplementaires pour forcer la borne a cinq.
        $this->insererPistes($this->filialeA, $tiers, $membre, 6, 'qualification');
        DB::table('core_piste')->where('intitule', 'like', 'Piste en masse%')->update(['created_at' => now()->subDays(60)]);

        // Non dormante (activite recente) : jamais dans la liste.
        $nonDormante = Piste::factory()->for($this->filialeA, 'filiale')->for($tiers, 'tiers')->for($membre, 'porteur')->create(['statut' => 'en_cours']);
        Activite::factory()->for($this->filialeA, 'filiale')->for($tiers, 'tiers')->create(['piste_id' => $nonDormante->getKey(), 'date_heure' => now()]);

        $reponse = $this->requeteAvec($responsable)->getJson('/api/v1/suivi/tableaux-de-bord/equipe');

        $reponse->assertOk();
        $reponse->assertJsonPath('pistes_dormantes.nombre', 8);
        $liste = $reponse->json('pistes_dormantes.liste');
        $this->assertCount(5, $liste);
        // La piste SANS AUCUNE activite est la PLUS dormante : EN TETE.
        $this->assertSame($sansActivite->getKey(), $liste[0]['id']);
        $this->assertNull($liste[0]['derniere_activite_le']);
        $ids = array_column($liste, 'id');
        $this->assertNotContains($nonDormante->getKey(), $ids);
        $this->assertSame($tiers->getKey(), $liste[0]['tiers']['id']);
        $this->assertSame($membre->getKey(), $liste[0]['commercial']['id']);
    }

    /**
     * comptes_non_travailles_liste (racine) : AU PLUS CINQ, TRIEE PAR DATE
     * D'AFFECTATION LA PLUS ANCIENNE D'ABORD.
     */
    public function test_equipe_comptes_non_travailles_liste_bornee_et_triee(): void
    {
        $equipe = Equipe::factory()->for($this->filialeA, 'filiale')->create();
        $responsable = $this->utilisateur($this->filialeA, 'responsable_commercial', $equipe);
        $membre = $this->utilisateur($this->filialeA, 'commercial', $equipe);

        $tiersAncien = Tiers::factory()->for($this->filialeA, 'filiale')->create();
        $affectationAncienne = AffectationCompte::factory()->for($this->filialeA, 'filiale')->for($tiersAncien, 'tiers')->create([
            'commercial_id' => $membre->getKey(), 'statut' => 'affectee',
        ]);
        $affectationAncienne->forceFill(['created_at' => now()->subDays(60)])->save();

        $tiersRecent = Tiers::factory()->for($this->filialeA, 'filiale')->create();
        $affectationRecente = AffectationCompte::factory()->for($this->filialeA, 'filiale')->for($tiersRecent, 'tiers')->create([
            'commercial_id' => $membre->getKey(), 'statut' => 'affectee',
        ]);
        $affectationRecente->forceFill(['created_at' => now()->subDays(20)])->save();

        $reponse = $this->requeteAvec($responsable)->getJson('/api/v1/suivi/tableaux-de-bord/equipe');

        $reponse->assertOk();
        $reponse->assertJsonPath('comptes_non_travailles', 2);
        $liste = $reponse->json('comptes_non_travailles_liste');
        $this->assertCount(2, $liste);
        // Le compte non travaille depuis le PLUS LONGTEMPS est EN TETE.
        $this->assertSame($affectationAncienne->getKey(), $liste[0]['affectation_id']);
        $this->assertSame($tiersAncien->getKey(), $liste[0]['tiers']['id']);
        $this->assertSame($membre->getKey(), $liste[0]['commercial']['id']);
        $this->assertSame($affectationRecente->getKey(), $liste[1]['affectation_id']);
    }

    /**
     * conversions_en_attente : LECTURE PURE de core_historique_statut_tiers
     * a nouveau_statut = 'client' ET valide_par NULL (RG-25, ADR-L2-04),
     * SCOPEE PAR created_by (LE DEMANDEUR, pas le titulaire du compte).
     */
    public function test_equipe_conversions_en_attente_filtre_par_demandeur_et_exclut_les_validees(): void
    {
        $equipe = Equipe::factory()->for($this->filialeA, 'filiale')->create();
        $responsable = $this->utilisateur($this->filialeA, 'responsable_commercial', $equipe);
        $membre = $this->utilisateur($this->filialeA, 'commercial', $equipe);
        $horsEquipe = $this->utilisateur($this->filialeA, 'commercial');

        $tiersEnAttente = Tiers::factory()->for($this->filialeA, 'filiale')->create(['statut' => 'prospect']);
        HistoriqueStatutTiers::query()->create([
            'filiale_id' => $this->filialeA->getKey(),
            'tiers_id' => $tiersEnAttente->getKey(),
            'ancien_statut' => 'prospect',
            'nouveau_statut' => 'client',
            'date' => now()->subDays(3),
            'valide_par' => null,
            'created_by' => $membre->getKey(),
        ]);

        // DEJA VALIDEE : exclue (valide_par non nul).
        $tiersValide = Tiers::factory()->for($this->filialeA, 'filiale')->create(['statut' => 'client']);
        HistoriqueStatutTiers::query()->create([
            'filiale_id' => $this->filialeA->getKey(),
            'tiers_id' => $tiersValide->getKey(),
            'ancien_statut' => 'prospect',
            'nouveau_statut' => 'client',
            'date' => now()->subDays(5),
            'valide_par' => $responsable->getKey(),
            'created_by' => $membre->getKey(),
        ]);

        // DEMANDEUR HORS EQUIPE : exclue du perimetre $membreIds.
        $tiersHorsEquipe = Tiers::factory()->for($this->filialeA, 'filiale')->create(['statut' => 'prospect']);
        HistoriqueStatutTiers::query()->create([
            'filiale_id' => $this->filialeA->getKey(),
            'tiers_id' => $tiersHorsEquipe->getKey(),
            'ancien_statut' => 'prospect',
            'nouveau_statut' => 'client',
            'date' => now()->subDay(),
            'valide_par' => null,
            'created_by' => $horsEquipe->getKey(),
        ]);

        $reponse = $this->requeteAvec($responsable)->getJson('/api/v1/suivi/tableaux-de-bord/equipe');

        $reponse->assertOk();
        $liste = $reponse->json('conversions_en_attente');
        $this->assertCount(1, $liste);
        $this->assertSame($tiersEnAttente->getKey(), $liste[0]['tiers']['id']);
        $this->assertSame($membre->getKey(), $liste[0]['demande_par']['id']);
    }

    // ==================================================================
    // GET /suivi/tableaux-de-bord/equipe — ADDENDUM (mission BI
    // dirigeant_groupe, 14/10/2026, decision utilisateur explicite,
    // docs/decisions.md, appel SANS ?equipe_id, vue filiale entiere)
    // ==================================================================

    /**
     * ActivitesParCommercial.dynamique : GENERALISE tendanceDepuis() (MEME
     * SEUILS +-15 %) a chaque membre.
     */
    public function test_activites_par_commercial_dynamique_en_progression_stable_en_baisse(): void
    {
        $responsable = $this->utilisateur($this->filialeA, 'responsable_commercial');

        $lundiCourant = Carbon::now()->startOfWeek(Carbon::MONDAY);
        $debut4Semaines = $lundiCourant->copy()->subWeeks(4);

        $enProgression = $this->utilisateur($this->filialeA, 'commercial');
        // precedent=0, actuel=1 -> en_progression (0*400 > ... faux, 1*400>0*115 vrai).
        Activite::factory()->for($this->filialeA, 'filiale')->create(['auteur_id' => $enProgression->getKey(), 'date_heure' => Carbon::now()]);

        $enBaisse = $this->utilisateur($this->filialeA, 'commercial');
        // precedent=8 (sur 4 semaines), actuel=0 -> en_baisse.
        Activite::factory()->for($this->filialeA, 'filiale')->count(8)->create(['auteur_id' => $enBaisse->getKey(), 'date_heure' => $debut4Semaines->copy()->addDay()]);

        $stable = $this->utilisateur($this->filialeA, 'commercial');
        // Aucune activite du tout -> tendanceDepuis(0, 0) = stable.

        $reponse = $this->requeteAvec($responsable)->getJson('/api/v1/suivi/tableaux-de-bord/equipe');

        $reponse->assertOk();
        $lignes = $this->parCommercialId($reponse->json('activites_par_commercial'));
        $this->assertSame('en_progression', $lignes[$enProgression->getKey()]['dynamique']);
        $this->assertSame('en_baisse', $lignes[$enBaisse->getKey()]['dynamique']);
        $this->assertSame('stable', $lignes[$stable->getKey()]['dynamique']);
    }

    /**
     * ActivitesParCommercial.taux_transformation : REUTILISE
     * IndicateursCommerciaux::parPorteur(), MEME DEFINITION QUE PARTOUT
     * AILLEURS (devis acceptes / devis emis).
     */
    public function test_activites_par_commercial_taux_transformation(): void
    {
        $responsable = $this->utilisateur($this->filialeA, 'responsable_commercial');
        $membre = $this->utilisateur($this->filialeA, 'commercial');
        $tiers = Tiers::factory()->for($this->filialeA, 'filiale')->create();

        $piste = Piste::factory()->for($this->filialeA, 'filiale')->for($tiers, 'tiers')->for($membre, 'porteur')->create();
        Devis::factory()->for($this->filialeA, 'filiale')->for($piste, 'piste')->emis()->create(['statut' => 'accepte', 'date_acceptation' => now()->toDateString()]);

        $reponse = $this->requeteAvec($responsable)->getJson('/api/v1/suivi/tableaux-de-bord/equipe');

        $reponse->assertOk();
        $lignes = $this->parCommercialId($reponse->json('activites_par_commercial'));
        $this->assertSame('1.0000', $lignes[$membre->getKey()]['taux_transformation']['valeur']);
        // BUG-L7-02 (15/10/2026) : le responsable_commercial n'est pas un
        // commercial au sens de ce tableau, sa ligne n'existe plus (avant ce
        // correctif, elle existait a vide : voir docs/decisions.md).
        $this->assertArrayNotHasKey($responsable->getKey(), $lignes);
    }

    /**
     * nombre_equipes : COUNT des equipes ACTIVES de la filiale, INDEPENDANT
     * de ?equipe_id.
     */
    public function test_nombre_equipes_compte_les_equipes_actives_de_la_filiale(): void
    {
        $equipeUne = Equipe::factory()->for($this->filialeA, 'filiale')->create(['actif' => true]);
        $responsable = $this->utilisateur($this->filialeA, 'responsable_commercial', $equipeUne);
        Equipe::factory()->for($this->filialeA, 'filiale')->create(['actif' => true]);
        Equipe::factory()->for($this->filialeA, 'filiale')->create(['actif' => false]);
        // Une equipe d'une AUTRE filiale : jamais comptee.
        Equipe::factory()->for($this->filialeB, 'filiale')->create(['actif' => true]);

        $reponse = $this->requeteAvec($responsable)->getJson('/api/v1/suivi/tableaux-de-bord/equipe');

        $reponse->assertOk();
        $reponse->assertJsonPath('nombre_equipes', 2);
    }

    /**
     * pipeline_par_statut : une ligne par statut REELLEMENT PRESENT, avec
     * le MONTANT DE DEVIS ACTIF (ARB-L7-02, devis non-brouillon le plus
     * recent de la piste).
     */
    public function test_pipeline_par_statut_avec_montant_devis_actif(): void
    {
        $responsable = $this->utilisateur($this->filialeA, 'responsable_commercial');
        $membre = $this->utilisateur($this->filialeA, 'commercial');
        $tiers = Tiers::factory()->for($this->filialeA, 'filiale')->create();

        $pisteOffre = Piste::factory()->for($this->filialeA, 'filiale')->for($tiers, 'tiers')->for($membre, 'porteur')->create(['statut' => 'offre_emise']);
        Devis::factory()->for($this->filialeA, 'filiale')->for($pisteOffre, 'piste')->emis()->create(['total_ht' => 5_000_000]);

        $pisteNegociationSansDevis = Piste::factory()->for($this->filialeA, 'filiale')->for($tiers, 'tiers')->for($membre, 'porteur')->create(['statut' => 'negociation']);

        // ARCHIVEE : exclue.
        Piste::factory()->for($this->filialeA, 'filiale')->for($tiers, 'tiers')->for($membre, 'porteur')->create(['statut' => 'qualification', 'archive' => true]);

        $reponse = $this->requeteAvec($responsable)->getJson('/api/v1/suivi/tableaux-de-bord/equipe');

        $reponse->assertOk();
        $parStatut = $reponse->json('pipeline_par_statut');
        $parStatutCle = [];
        foreach ($parStatut as $ligne) {
            $parStatutCle[$ligne['statut']] = $ligne;
        }

        $this->assertArrayNotHasKey('qualification', $parStatutCle);
        $this->assertSame(1, $parStatutCle['offre_emise']['nombre']);
        $this->assertSame(5_000_000, $parStatutCle['offre_emise']['montant_devis_actif']);
        $this->assertSame(1, $parStatutCle['negociation']['nombre']);
        $this->assertSame(0, $parStatutCle['negociation']['montant_devis_actif']);
    }

    /**
     * pistes_a_fort_enjeu : AU PLUS CINQ, TRIEES PAR montant_devis_courant
     * DECROISSANT, les pistes SANS DEVIS en dernier — DIFFERENT de
     * mes_pistes_recentes (triee par recence, scopee a UN commercial).
     */
    public function test_pistes_a_fort_enjeu_triees_par_montant_decroissant(): void
    {
        $responsable = $this->utilisateur($this->filialeA, 'responsable_commercial');
        $membre = $this->utilisateur($this->filialeA, 'commercial');
        $tiers = Tiers::factory()->for($this->filialeA, 'filiale')->create();

        $pisteMoyenne = Piste::factory()->for($this->filialeA, 'filiale')->for($tiers, 'tiers')->for($membre, 'porteur')->create(['intitule' => 'Piste moyenne']);
        Devis::factory()->for($this->filialeA, 'filiale')->for($pisteMoyenne, 'piste')->emis()->create(['total_ht' => 3_000_000]);

        $pisteForte = Piste::factory()->for($this->filialeA, 'filiale')->for($tiers, 'tiers')->for($membre, 'porteur')->create(['intitule' => 'Piste forte']);
        Devis::factory()->for($this->filialeA, 'filiale')->for($pisteForte, 'piste')->emis()->create(['total_ht' => 9_000_000]);

        $pisteSansDevis = Piste::factory()->for($this->filialeA, 'filiale')->for($tiers, 'tiers')->for($membre, 'porteur')->create(['intitule' => 'Piste sans devis']);

        $reponse = $this->requeteAvec($responsable)->getJson('/api/v1/suivi/tableaux-de-bord/equipe');

        $reponse->assertOk();
        $liste = $reponse->json('pistes_a_fort_enjeu');
        $this->assertCount(3, $liste);
        $this->assertSame($pisteForte->getKey(), $liste[0]['id']);
        $this->assertSame(9_000_000, $liste[0]['montant_devis_courant']);
        $this->assertSame($pisteMoyenne->getKey(), $liste[1]['id']);
        // SANS DEVIS : EN DERNIER, montant null (jamais 0).
        $this->assertSame($pisteSansDevis->getKey(), $liste[2]['id']);
        $this->assertNull($liste[2]['montant_devis_courant']);
    }

    /**
     * actions_en_retard_semaine_precedente : MEME DEFINITION QUE
     * actions_en_retard (racine) mais avec le jour de reference decale de
     * SEPT JOURS EN ARRIERE — DECISION ASSUMEE, indicateur RETROSPECTIF.
     */
    public function test_actions_en_retard_semaine_precedente_decale_le_jour_de_reference_de_sept_jours(): void
    {
        $responsable = $this->utilisateur($this->filialeA, 'responsable_commercial');
        $membre = $this->utilisateur($this->filialeA, 'commercial');

        // Echeance il y a 10 jours : EN RETARD aujourd'hui ET il y a 7 jours.
        ActionSuivi::factory()->for($this->filialeA, 'filiale')->create([
            'responsable_id' => $membre->getKey(), 'statut' => 'a_faire', 'echeance' => now()->subDays(10)->toDateString(),
        ]);
        // Echeance il y a 3 jours : EN RETARD aujourd'hui, PAS il y a 7 jours
        // (echeance > jour_de_reference - 7 jours a cette date-la).
        ActionSuivi::factory()->for($this->filialeA, 'filiale')->create([
            'responsable_id' => $membre->getKey(), 'statut' => 'a_faire', 'echeance' => now()->subDays(3)->toDateString(),
        ]);

        $reponse = $this->requeteAvec($responsable)->getJson('/api/v1/suivi/tableaux-de-bord/equipe');

        $reponse->assertOk();
        $reponse->assertJsonPath('actions_en_retard', 2);
        $reponse->assertJsonPath('actions_en_retard_semaine_precedente', 1);
    }

    // ==================================================================
    // GET /suivi/indicateurs
    // ==================================================================

    public function test_indicateurs_rend_les_six_indicateurs_avec_numerateur_et_denominateur(): void
    {
        $alice = $this->utilisateur($this->filialeA, 'commercial');
        $tiers = Tiers::factory()->for($this->filialeA, 'filiale')->create();

        $pisteUne = Piste::factory()->for($this->filialeA, 'filiale')->for($tiers, 'tiers')->for($alice, 'porteur')->create();
        $pisteDeux = Piste::factory()->for($this->filialeA, 'filiale')->for($tiers, 'tiers')->for($alice, 'porteur')->create();

        Devis::factory()->for($this->filialeA, 'filiale')->for($pisteUne, 'piste')->emis()->create([
            'statut' => 'accepte', 'date_acceptation' => now()->toDateString(), 'total_ht' => 2_000_000,
        ]);
        Devis::factory()->for($this->filialeA, 'filiale')->for($pisteDeux, 'piste')->emis()->create(['total_ht' => 2_000_000]);

        $reponse = $this->requeteAvec($alice)->getJson('/api/v1/suivi/indicateurs');

        $reponse->assertOk();
        $this->assertSame(
            [
                'periode', 'filiales_retenues',
                'taux_conversion_prospect_client', 'taux_transformation',
                'delai_moyen_premier_contact_offre_jours', 'ticket_moyen_devis_accepte',
                'remise_moyenne_consentie_montant', 'remise_moyenne_consentie_taux',
                'couverture_decisionnelle_moyenne',
            ],
            array_keys($reponse->json())
        );
        $reponse->assertJsonPath('filiales_retenues', 1);
        $reponse->assertJsonPath('taux_transformation.numerateur', 1);
        $reponse->assertJsonPath('taux_transformation.denominateur', 2);
        // AUCUN NOMBRE JSON A VIRGULE : le taux est une CHAINE a quatre decimales.
        $this->assertSame('0.5000', $reponse->json('taux_transformation.valeur'));
        $this->assertIsString($reponse->json('taux_transformation.valeur'));
        $reponse->assertJsonPath('ticket_moyen_devis_accepte.valeur', 2_000_000);
    }

    public function test_indicateurs_sans_donnee_rendent_null_et_jamais_zero(): void
    {
        $alice = $this->utilisateur($this->filialeA, 'commercial');

        $reponse = $this->requeteAvec($alice)->getJson('/api/v1/suivi/indicateurs');

        $reponse->assertOk();
        foreach ([
            'taux_conversion_prospect_client', 'taux_transformation',
            'delai_moyen_premier_contact_offre_jours', 'ticket_moyen_devis_accepte',
            'remise_moyenne_consentie_montant', 'remise_moyenne_consentie_taux',
            'couverture_decisionnelle_moyenne',
        ] as $indicateur) {
            $this->assertNull($reponse->json($indicateur.'.valeur'), $indicateur.' doit valoir null, jamais 0');
            $this->assertSame(0, $reponse->json($indicateur.'.denominateur'), $indicateur.' : denominateur nul');
        }
    }

    public function test_indicateurs_ne_comptent_jamais_les_devis_dune_autre_filiale(): void
    {
        $alice = $this->utilisateur($this->filialeA, 'commercial');
        $etranger = $this->utilisateur($this->filialeB, 'commercial');
        $tiersB = Tiers::factory()->for($this->filialeB, 'filiale')->create();
        $pisteB = Piste::factory()->for($this->filialeB, 'filiale')->for($tiersB, 'tiers')->for($etranger, 'porteur')->create();

        Devis::factory()->for($this->filialeB, 'filiale')->for($pisteB, 'piste')->emis()->count(5)->create();

        $reponse = $this->requeteAvec($alice)->getJson('/api/v1/suivi/indicateurs');

        $reponse->assertOk();
        $reponse->assertJsonPath('filiales_retenues', 1);
        $reponse->assertJsonPath('taux_transformation.denominateur', 0);
        $reponse->assertJsonPath('taux_transformation.valeur', null);
    }

    public function test_indicateurs_filtre_filiale_id_hors_perimetre_rend_200_vide_et_jamais_403(): void
    {
        $alice = $this->utilisateur($this->filialeA, 'commercial');

        $reponse = $this->requeteAvec($alice)
            ->getJson('/api/v1/suivi/indicateurs?filiale_id[]='.$this->filialeB->getKey());

        $reponse->assertOk();
        $reponse->assertJsonPath('filiales_retenues', 0);
        $reponse->assertJsonPath('taux_transformation.valeur', null);
    }

    public function test_indicateurs_refusent_un_admin_groupe_en_403(): void
    {
        $admin = Utilisateur::factory()->compteGroupe()->create();
        $admin->assignRole('admin_groupe');

        $this->requeteAvec($admin, $this->filialeA->getKey())
            ->getJson('/api/v1/suivi/indicateurs')
            ->assertStatus(403);
    }

    public function test_indicateurs_module_inactif_rend_404(): void
    {
        $filialeSansSuivi = Filiale::factory()->for($this->groupe)->create();
        $alice = $this->utilisateur($filialeSansSuivi, 'commercial');

        $this->requeteAvec($alice)->getJson('/api/v1/suivi/indicateurs')->assertStatus(404);
    }

    public function test_indicateurs_du_posterieur_a_au_rend_422(): void
    {
        $alice = $this->utilisateur($this->filialeA, 'commercial');

        $this->requeteAvec($alice)
            ->getJson('/api/v1/suivi/indicateurs?du=2026-09-30&au=2026-09-01')
            ->assertStatus(422);
    }

    public function test_indicateurs_sans_jeton_rend_401(): void
    {
        $this->getJson('/api/v1/suivi/indicateurs')->assertStatus(401);
    }

    // ==================================================================
    // GET /suivi/indicateurs — ADDENDUM 12/10/2026 (ecart maquette
    // « Ecran 14 : Indicateurs de performance », Ecart 2 « Par commercial »)
    // ==================================================================

    public function test_indicateurs_sans_equipe_resolue_ne_contient_pas_par_commercial(): void
    {
        $alice = $this->utilisateur($this->filialeA, 'commercial');

        $reponse = $this->requeteAvec($alice)->getJson('/api/v1/suivi/indicateurs');

        $reponse->assertOk();
        // ADDITIF ET OPTIONNEL : la cle est ABSENTE, jamais null ni [].
        $this->assertArrayNotHasKey('par_commercial', $reponse->json());
    }

    public function test_indicateurs_par_commercial_resout_implicitement_lequipe_du_responsable(): void
    {
        $equipe = Equipe::factory()->for($this->filialeA, 'filiale')->create();
        $responsable = $this->utilisateur($this->filialeA, 'responsable_commercial', $equipe);
        $membre = $this->utilisateur($this->filialeA, 'commercial', $equipe);
        $tiers = Tiers::factory()->for($this->filialeA, 'filiale')->create();

        $piste = Piste::factory()->for($this->filialeA, 'filiale')->for($tiers, 'tiers')->for($membre, 'porteur')->create();
        Devis::factory()->for($this->filialeA, 'filiale')->for($piste, 'piste')->emis()->create([
            'statut' => 'accepte', 'date_acceptation' => now()->toDateString(),
        ]);

        $reponse = $this->requeteAvec($responsable)->getJson('/api/v1/suivi/indicateurs');

        $reponse->assertOk();
        $lignes = $this->parCommercialId($reponse->json('par_commercial'));

        // CHAQUE MEMBRE DE L'EQUIPE RECOIT UNE LIGNE, Y COMPRIS LE
        // RESPONSABLE LUI-MEME (membre au sens equipe_id).
        $this->assertArrayHasKey($membre->getKey(), $lignes);
        $this->assertArrayHasKey($responsable->getKey(), $lignes);
        $this->assertSame(
            ['commercial', 'taux_transformation', 'delai_moyen_premier_contact_offre_jours', 'remise_moyenne_consentie_taux', 'couverture_decisionnelle_moyenne'],
            array_keys($lignes[$membre->getKey()])
        );
        $this->assertSame('1.0000', $lignes[$membre->getKey()]['taux_transformation']['valeur']);
        $this->assertIsString($lignes[$membre->getKey()]['taux_transformation']['valeur']);

        // LE RESPONSABLE N'A AUCUN DEVIS : UNE LIGNE A VIDE, JAMAIS ABSENTE.
        $this->assertNull($lignes[$responsable->getKey()]['taux_transformation']['valeur']);
        $this->assertSame(0, $lignes[$responsable->getKey()]['taux_transformation']['denominateur']);
    }

    public function test_indicateurs_par_commercial_avec_equipe_id_explicite_pour_un_dg_filiale(): void
    {
        $equipe = Equipe::factory()->for($this->filialeA, 'filiale')->create();
        $dg = $this->utilisateur($this->filialeA, 'dg_filiale');
        $membre = $this->utilisateur($this->filialeA, 'commercial', $equipe);
        $horsEquipe = $this->utilisateur($this->filialeA, 'commercial');

        $reponse = $this->requeteAvec($dg)
            ->getJson('/api/v1/suivi/indicateurs?equipe_id='.$equipe->getKey());

        $reponse->assertOk();
        $ids = array_column(array_column($reponse->json('par_commercial'), 'commercial'), 'id');
        $this->assertContains($membre->getKey(), $ids);
        $this->assertNotContains($horsEquipe->getKey(), $ids);
    }

    public function test_indicateurs_par_commercial_couverture_decisionnelle_ventilee_par_membre(): void
    {
        $equipe = Equipe::factory()->for($this->filialeA, 'filiale')->create();
        $responsable = $this->utilisateur($this->filialeA, 'responsable_commercial', $equipe);
        $membre = $this->utilisateur($this->filialeA, 'commercial', $equipe);
        $tiers = Tiers::factory()->for($this->filialeA, 'filiale')->create();

        $piste = Piste::factory()->for($this->filialeA, 'filiale')->for($tiers, 'tiers')->for($membre, 'porteur')->create();
        // Spectre entierement de poids 4, aucun decideur rencontre : ratio
        // MESURE A ZERO ('0.0000'), jamais null (RG-09, denominateur > 0).
        SpectrePiste::factory()->for($this->filialeA, 'filiale')->for($piste, 'piste')->create([
            'contact_id' => null,
            'poids' => 4,
        ]);

        $reponse = $this->requeteAvec($responsable)->getJson('/api/v1/suivi/indicateurs');

        $reponse->assertOk();
        $lignes = $this->parCommercialId($reponse->json('par_commercial'));
        $this->assertSame('0.0000', $lignes[$membre->getKey()]['couverture_decisionnelle_moyenne']['valeur']);
        $this->assertSame(1, $lignes[$membre->getKey()]['couverture_decisionnelle_moyenne']['denominateur']);
        // Le responsable n'a AUCUNE piste : couverture indefinie, null.
        $this->assertNull($lignes[$responsable->getKey()]['couverture_decisionnelle_moyenne']['valeur']);
    }

    // ==================================================================
    // GET /suivi/indicateurs — ADDENDUM 15/10/2026 (mission BI
    // dirigeant_groupe, decision utilisateur explicite, docs/decisions.md) :
    // 'par_commercial' GENERALISE A UNE FILIALE ENTIERE quand ?equipe_id est
    // ABSENT et ?filiale_id resout EXACTEMENT une filiale du perimetre
    // effectif (capture « filtre Burkina Faso »).
    // ==================================================================

    public function test_indicateurs_par_commercial_apparait_avec_filiale_id_seul_resolvant_une_filiale(): void
    {
        $equipeUn = Equipe::factory()->for($this->filialeA, 'filiale')->create();
        $equipeDeux = Equipe::factory()->for($this->filialeA, 'filiale')->create();

        // DEUX commerciaux de la filiale A, dans DEUX EQUIPES DIFFERENTES :
        // la decomposition doit TOUTES LES REUNIR, TOUTES EQUIPES CONFONDUES.
        $commercialEquipeUn = $this->utilisateur($this->filialeA, 'commercial', $equipeUn);
        $commercialEquipeDeux = $this->utilisateur($this->filialeA, 'commercial', $equipeDeux);
        // UN responsable_commercial ET UN dg_filiale de la MEME filiale :
        // NE PORTENT PAS LE ROLE 'commercial', DOIVENT ETRE EXCLUS.
        $responsable = $this->utilisateur($this->filialeA, 'responsable_commercial', $equipeUn);
        $dgFiliale = $this->utilisateur($this->filialeA, 'dg_filiale');
        // Un commercial D'UNE AUTRE FILIALE (B) : DOIT ETRE EXCLU.
        $commercialAutreFiliale = $this->utilisateur($this->filialeB, 'commercial');

        $dirigeant = $this->dirigeantDe($this->filialeA, $this->filialeB);

        // X-Filiale-Id EST ICI VOLONTAIREMENT FOURNI (narrowing a la seule
        // filiale A) pour isoler CE scenario precis (?filiale_id resolvant
        // EXACTEMENT une filiale) de celui, DISTINCT, couvert par
        // test_indicateurs_sans_x_filiale_id_dirigeant_groupe_perimetre_entier_rend_200
        // ci-dessous (aucun en-tete, perimetre entier). Depuis BUG-L7-04
        // (22/10/2026, docs/decisions.md), X-Filiale-Id N'EST PLUS
        // OBLIGATOIRE pour un dirigeant_groupe pur sur cette route (GET
        // /suivi/indicateurs vit desormais sous 'module.repli_perimetre:
        // suivi', PAS 'module:suivi') : il reste simplement ACCEPTE et
        // produit le MEME retrecissement qu'avant.
        $reponse = $this->requeteAvec($dirigeant, $this->filialeA->getKey())
            ->getJson('/api/v1/suivi/indicateurs?filiale_id[]='.$this->filialeA->getKey());

        $reponse->assertOk();
        $ids = array_column(array_column($reponse->json('par_commercial'), 'commercial'), 'id');

        $this->assertContains($commercialEquipeUn->getKey(), $ids);
        $this->assertContains($commercialEquipeDeux->getKey(), $ids);
        $this->assertNotContains($responsable->getKey(), $ids);
        $this->assertNotContains($dgFiliale->getKey(), $ids);
        $this->assertNotContains($commercialAutreFiliale->getKey(), $ids);
    }

    public function test_indicateurs_par_commercial_absent_quand_le_perimetre_effectif_compte_plusieurs_filiales(): void
    {
        $this->utilisateur($this->filialeA, 'commercial');
        $this->utilisateur($this->filialeB, 'commercial');

        $dirigeant = $this->dirigeantDe($this->filialeA, $this->filialeB);

        // ?filiale_id FOURNI, MAIS RESOUT DEUX FILIALES (PAS « exactement
        // une ») : par_commercial reste ABSENT, AUCUNE REGRESSION.
        $reponseDeuxFiliales = $this->requeteAvec($dirigeant, $this->filialeA->getKey())
            ->getJson('/api/v1/suivi/indicateurs?filiale_id[]='.$this->filialeA->getKey().'&filiale_id[]='.$this->filialeB->getKey());

        $reponseDeuxFiliales->assertOk();
        $this->assertArrayNotHasKey('par_commercial', $reponseDeuxFiliales->json());

        // ?filiale_id ABSENT (perimetre effectif = tout le perimetre de
        // supervision, deux filiales) : par_commercial reste ABSENT, MEME
        // COMPORTEMENT QU'AVANT CETTE MISSION.
        $reponseSansFiltre = $this->requeteAvec($dirigeant, $this->filialeA->getKey())->getJson('/api/v1/suivi/indicateurs');

        $reponseSansFiltre->assertOk();
        $this->assertArrayNotHasKey('par_commercial', $reponseSansFiltre->json());
    }

    // ==================================================================
    // GET /suivi/indicateurs et GET /suivi/indicateurs/evolution-mensuelle
    // — BUG-L7-04 (docs/decisions.md, 22/10/2026). Un dirigeant_groupe pur
    // (compte multi-filiale, filiale_id NULL) etait rejete en 404 par
    // Modules\Core\Http\Middleware\ModuleActif AVANT MEME D'ATTEINDRE le
    // controleur quand AUCUN en-tete X-Filiale-Id n'etait fourni — y
    // compris la vue par defaut « Toutes les filiales ». Les deux routes
    // vivent desormais sous 'module.repli_perimetre:suivi'
    // (Modules\Core\Http\Middleware\ModuleActifAvecRepliSurPerimetre),
    // reserve a elles deux seules.
    //
    // test_indicateurs_par_commercial_absent_quand_le_perimetre_effectif_
    // compte_plusieurs_filiales CI-DESSUS PRETENDAIT DEJA TESTER CE CAS
    // (« sans filtre ») MAIS ENVOYAIT TOUJOURS X-Filiale-Id (requeteAvec()
    // avec son second argument) : le vrai cas « aucun en-tete du tout »
    // n'avait donc jamais ete teste. Les deux tests suivants le couvrent
    // explicitement, sans en-tete.
    // ==================================================================

    public function test_indicateurs_sans_x_filiale_id_dirigeant_groupe_perimetre_entier_rend_200(): void
    {
        $this->utilisateur($this->filialeA, 'commercial');
        $this->utilisateur($this->filialeB, 'commercial');

        $dirigeant = $this->dirigeantDe($this->filialeA, $this->filialeB);

        // AUCUN en-tete X-Filiale-Id : requeteAvec() SANS second argument.
        $reponse = $this->requeteAvec($dirigeant)->getJson('/api/v1/suivi/indicateurs');

        $reponse->assertOk();
        $reponse->assertJsonPath('filiales_retenues', 2);
    }

    public function test_evolution_mensuelle_sans_x_filiale_id_dirigeant_groupe_perimetre_entier_rend_200(): void
    {
        $this->utilisateur($this->filialeA, 'commercial');
        $this->utilisateur($this->filialeB, 'commercial');

        $dirigeant = $this->dirigeantDe($this->filialeA, $this->filialeB);

        $reponse = $this->requeteAvec($dirigeant)->getJson('/api/v1/suivi/indicateurs/evolution-mensuelle');

        $reponse->assertOk();
        $reponse->assertJsonPath('filiales_retenues', 2);
    }

    public function test_indicateurs_dirigeant_groupe_sans_perimetre_de_supervision_rend_404(): void
    {
        // dirigeantDe() SANS ARGUMENT : aucune ligne core_perimetre_supervision
        // creee, perimetreDeSupervision() rend [] — NON-REGRESSION, aucun
        // acces nouveau n'est cree pour un role qui n'en avait pas.
        $dirigeant = $this->dirigeantDe();

        $this->requeteAvec($dirigeant)->getJson('/api/v1/suivi/indicateurs')->assertStatus(404);
        $this->requeteAvec($dirigeant)->getJson('/api/v1/suivi/indicateurs/evolution-mensuelle')->assertStatus(404);
    }

    public function test_indicateurs_dirigeant_groupe_module_inactif_sur_tout_le_perimetre_rend_404(): void
    {
        $filialeC = Filiale::factory()->for($this->groupe)->create();
        $filialeD = Filiale::factory()->for($this->groupe)->create();
        // AUCUNE ligne core_module_filiale pour C ni D : module 'suivi'
        // INACTIF sur les deux (RGL1-02, « une ligne absente vaut
        // inactive » — ActivationModule::estActif()/filialesActives()).
        $dirigeant = $this->dirigeantDe($filialeC, $filialeD);

        $this->requeteAvec($dirigeant)->getJson('/api/v1/suivi/indicateurs')->assertStatus(404);
        $this->requeteAvec($dirigeant)->getJson('/api/v1/suivi/indicateurs/evolution-mensuelle')->assertStatus(404);
    }

    public function test_indicateurs_roles_mono_filiale_restent_inchanges_sans_en_tete(): void
    {
        // AUCUN ROLE MONO-FILIALE NE PASSE PAR LA BRANCHE PERIMETRE : chacun
        // porte deja sa propre filiale_id, resolue EXACTEMENT comme avant
        // cette mission (premiere branche de ModuleActifAvecRepliSurPerimetre
        // ::resoudreFilialeDuContexte(), jamais besoin du repli).
        $commercial = $this->utilisateur($this->filialeA, 'commercial');
        $responsable = $this->utilisateur($this->filialeA, 'responsable_commercial');
        $dgFiliale = $this->utilisateur($this->filialeA, 'dg_filiale');

        foreach ([$commercial, $responsable, $dgFiliale] as $utilisateur) {
            $this->requeteAvec($utilisateur)->getJson('/api/v1/suivi/indicateurs')->assertOk();
            $this->requeteAvec($utilisateur)->getJson('/api/v1/suivi/indicateurs/evolution-mensuelle')->assertOk();
        }
    }

    // ==================================================================
    // GET /suivi/indicateurs/evolution-mensuelle — ADDENDUM 12/10/2026
    // (ecart maquette « Ecran 14 », Ecart 1 « Devis emis et acceptes par
    // mois »)
    // ==================================================================

    public function test_evolution_mensuelle_rend_six_mois_ordonnes_avec_des_zeros_pour_un_mois_sans_devis(): void
    {
        $alice = $this->utilisateur($this->filialeA, 'commercial');
        $tiers = Tiers::factory()->for($this->filialeA, 'filiale')->create();
        $piste = Piste::factory()->for($this->filialeA, 'filiale')->for($tiers, 'tiers')->for($alice, 'porteur')->create();

        Devis::factory()->for($this->filialeA, 'filiale')->for($piste, 'piste')->emis()->create([
            'statut' => 'accepte', 'date_acceptation' => now()->toDateString(),
        ]);

        $reponse = $this->requeteAvec($alice)->getJson('/api/v1/suivi/indicateurs/evolution-mensuelle');

        $reponse->assertOk();
        $this->assertSame(['jour_de_reference', 'filiales_retenues', 'mois'], array_keys($reponse->json()));
        $reponse->assertJsonPath('filiales_retenues', 1);
        $reponse->assertJsonPath('jour_de_reference', now()->toDateString());

        $mois = $reponse->json('mois');
        $this->assertCount(6, $mois);
        $this->assertSame(now()->format('Y-m'), $mois[5]['mois']);
        $this->assertSame(1, $mois[5]['devis_emis']);
        $this->assertSame(1, $mois[5]['devis_acceptes']);
        // Le mois le plus ancien de la fenetre (6 mois avant le mois
        // courant) n'a AUCUN devis : present dans la liste, a 0/0.
        $this->assertSame(now()->subMonths(5)->format('Y-m'), $mois[0]['mois']);
        $this->assertSame(0, $mois[0]['devis_emis']);
        $this->assertSame(0, $mois[0]['devis_acceptes']);
    }

    public function test_evolution_mensuelle_filiale_id_hors_perimetre_rend_six_mois_a_zero(): void
    {
        $alice = $this->utilisateur($this->filialeA, 'commercial');

        $reponse = $this->requeteAvec($alice)
            ->getJson('/api/v1/suivi/indicateurs/evolution-mensuelle?filiale_id[]='.$this->filialeB->getKey());

        $reponse->assertOk();
        $reponse->assertJsonPath('filiales_retenues', 0);
        $mois = $reponse->json('mois');
        $this->assertCount(6, $mois);
        foreach ($mois as $ligne) {
            $this->assertSame(0, $ligne['devis_emis']);
            $this->assertSame(0, $ligne['devis_acceptes']);
        }
    }

    public function test_evolution_mensuelle_ne_compte_jamais_les_devis_dune_autre_filiale(): void
    {
        $alice = $this->utilisateur($this->filialeA, 'commercial');
        $etranger = $this->utilisateur($this->filialeB, 'commercial');
        $tiersB = Tiers::factory()->for($this->filialeB, 'filiale')->create();
        $pisteB = Piste::factory()->for($this->filialeB, 'filiale')->for($tiersB, 'tiers')->for($etranger, 'porteur')->create();
        Devis::factory()->for($this->filialeB, 'filiale')->for($pisteB, 'piste')->emis()->create();

        $reponse = $this->requeteAvec($alice)->getJson('/api/v1/suivi/indicateurs/evolution-mensuelle');

        $reponse->assertOk();
        foreach ($reponse->json('mois') as $ligne) {
            $this->assertSame(0, $ligne['devis_emis']);
        }
    }

    public function test_evolution_mensuelle_refuse_un_admin_groupe_en_403(): void
    {
        $admin = Utilisateur::factory()->compteGroupe()->create();
        $admin->assignRole('admin_groupe');

        $this->requeteAvec($admin, $this->filialeA->getKey())
            ->getJson('/api/v1/suivi/indicateurs/evolution-mensuelle')
            ->assertStatus(403);
    }

    public function test_evolution_mensuelle_module_inactif_rend_404(): void
    {
        $filialeSansSuivi = Filiale::factory()->for($this->groupe)->create();
        $alice = $this->utilisateur($filialeSansSuivi, 'commercial');

        $this->requeteAvec($alice)->getJson('/api/v1/suivi/indicateurs/evolution-mensuelle')->assertStatus(404);
    }

    public function test_evolution_mensuelle_du_posterieur_a_au_rend_422(): void
    {
        $alice = $this->utilisateur($this->filialeA, 'commercial');

        $this->requeteAvec($alice)
            ->getJson('/api/v1/suivi/indicateurs/evolution-mensuelle?du=2026-09-30&au=2026-09-01')
            ->assertStatus(422);
    }

    public function test_evolution_mensuelle_sans_jeton_rend_401(): void
    {
        $this->getJson('/api/v1/suivi/indicateurs/evolution-mensuelle')->assertStatus(401);
    }
}
