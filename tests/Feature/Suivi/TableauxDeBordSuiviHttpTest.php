<?php

namespace Tests\Feature\Suivi;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Modules\Core\Models\Activite;
use Modules\Core\Models\Devis;
use Modules\Core\Models\Equipe;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Groupe;
use Modules\Core\Models\ModuleFiliale;
use Modules\Core\Models\PerimetreSupervision;
use Modules\Core\Models\Piste;
use Modules\Core\Models\Tiers;
use Modules\Core\Models\TypeActivite;
use Modules\Core\Models\Utilisateur;
use Modules\Suivi\Models\ActionSuivi;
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
            DB::table('core.piste')->insert($paquet);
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

        $this->assertSame(
            ['commercial', 'filiale', 'periode', 'pistes_par_statut', 'pistes_total', 'actions', 'activites_de_la_semaine', 'montant_devis_en_cours'],
            array_keys($reponse->json())
        );

        $parStatut = array_column($reponse->json('pistes_par_statut'), 'nombre', 'statut');
        ksort($parStatut);
        $this->assertSame(['gagnee' => 1, 'qualification' => 2], $parStatut);
        // Un statut sans piste est ABSENT, il n'est pas rendu a zero.
        $this->assertArrayNotHasKey('negociation', $parStatut);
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
            ['equipe', 'filiale', 'periode', 'activites_par_commercial', 'activites_total', 'devis_emis', 'pistes_dormantes'],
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
        // L'equipe compte SES membres, jamais un commercial hors equipe.
        $this->assertContains($membre->getKey(), $ids);
        $this->assertContains($responsable->getKey(), $ids);
        $this->assertNotContains($horsEquipe->getKey(), $ids);

        $rangMembre = (string) array_search($membre->getKey(), $ids, true);
        $rangResponsable = (string) array_search($responsable->getKey(), $ids, true);

        $reponse->assertJsonPath('activites_par_commercial.'.$rangMembre.'.total', 2);
        $reponse->assertJsonPath('activites_par_commercial.'.$rangMembre.'.par_type.0.type_activite.libelle', 'Rendez-vous');
        $reponse->assertJsonPath('activites_par_commercial.'.$rangMembre.'.par_type.0.nombre', 2);
        // Un membre SANS activite est rendu a zero : ICI le zero est voulu.
        $reponse->assertJsonPath('activites_par_commercial.'.$rangResponsable.'.total', 0);
        $reponse->assertJsonPath('activites_par_commercial.'.$rangResponsable.'.par_type', []);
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
        $this->assertContains($dg->getKey(), $ids);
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
}
