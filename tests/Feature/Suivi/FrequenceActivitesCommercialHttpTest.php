<?php

namespace Tests\Feature\Suivi;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Modules\Core\Models\Activite;
use Modules\Core\Models\Equipe;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Groupe;
use Modules\Core\Models\ModuleFiliale;
use Modules\Core\Models\TypeActivite;
use Modules\Core\Models\Utilisateur;
use Tests\Support\CreeLesRoles;
use Tests\TestCase;

/**
 * API-L7 operationId=frequenceActivitesCommercialSuivi — GET /suivi/
 * tableaux-de-bord/commercial/frequence-activites (mission BI commercial,
 * 14/10/2026, decision utilisateur explicite). MEME STRUCTURE QUE
 * Tests\Feature\Suivi\TableauxDeBordSuiviHttpTest (bloc « GET /suivi/
 * tableaux-de-bord/commercial »), IMITEE A DESSEIN : meme middleware, meme
 * Policy (voirCommercial).
 *
 * LE JOUR DE REFERENCE EST FIGE AU MERCREDI DE LA SEMAINE COURANTE (meme
 * discipline que TableauxDeBordSuiviHttpTest) : la semaine ISO 8601 et le
 * mois civil sont definis par rapport a ce jour, et un test lance un lundi
 * ou un dimanche mesurerait une fenetre differente sans le dire.
 */
class FrequenceActivitesCommercialHttpTest extends TestCase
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

    private function requeteAvec(Utilisateur $utilisateur): static
    {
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

    public function test_commercial_consulte_sa_propre_frequence_semaine_avec_zero_remplissage(): void
    {
        $alice = $this->utilisateur($this->filialeA, 'commercial');
        $type = TypeActivite::factory()->for($this->filialeA, 'filiale')->create(['libelle' => 'Appel']);

        $lundi = Carbon::now()->startOfWeek(Carbon::MONDAY);

        // Deux activites le lundi, meme type -> regroupees.
        Activite::factory()->for($this->filialeA, 'filiale')->for($type, 'typeActivite')->count(2)->create([
            'auteur_id' => $alice->getKey(), 'date_heure' => $lundi->copy()->setTime(9, 0),
        ]);
        // Une activite le mercredi (jour de reference).
        Activite::factory()->for($this->filialeA, 'filiale')->for($type, 'typeActivite')->create([
            'auteur_id' => $alice->getKey(), 'date_heure' => Carbon::now(),
        ]);
        // Hors fenetre : la semaine precedente, ne doit PAS compter.
        Activite::factory()->for($this->filialeA, 'filiale')->for($type, 'typeActivite')->create([
            'auteur_id' => $alice->getKey(), 'date_heure' => $lundi->copy()->subWeek(),
        ]);

        $reponse = $this->requeteAvec($alice)
            ->getJson('/api/v1/suivi/tableaux-de-bord/commercial/frequence-activites?periode=semaine');

        $reponse->assertOk();
        $reponse->assertJsonPath('commercial.id', $alice->getKey());
        $reponse->assertJsonPath('periode.type', 'semaine');
        $reponse->assertJsonPath('periode.du', $lundi->toDateString());
        $reponse->assertJsonPath('periode.au', $lundi->copy()->addDays(6)->toDateString());

        $jours = $reponse->json('jours');
        $this->assertCount(7, $jours);

        $parDate = array_column($jours, null, 'date');

        $ligneLundi = $parDate[$lundi->toDateString()];
        $this->assertSame(2, $ligneLundi['total']);
        $this->assertCount(1, $ligneLundi['par_type']);
        $this->assertSame('Appel', $ligneLundi['par_type'][0]['type_activite']['libelle']);
        $this->assertSame(2, $ligneLundi['par_type'][0]['nombre']);

        $ligneMercredi = $parDate[Carbon::now()->toDateString()];
        $this->assertSame(1, $ligneMercredi['total']);

        // ZERO-REMPLISSAGE : un jour sans activite (mardi) est PRESENT,
        // a_zero, jamais absent.
        $mardi = $lundi->copy()->addDay()->toDateString();
        $this->assertArrayHasKey($mardi, $parDate);
        $this->assertSame(0, $parDate[$mardi]['total']);
        $this->assertSame([], $parDate[$mardi]['par_type']);

        $reponse->assertJsonPath('total_periode', 3);
        $parTypePeriode = $reponse->json('par_type_periode');
        $this->assertCount(1, $parTypePeriode);
        $this->assertSame('Appel', $parTypePeriode[0]['type_activite']['libelle']);
        $this->assertSame(3, $parTypePeriode[0]['nombre']);
    }

    public function test_responsable_commercial_consulte_un_membre_de_son_equipe(): void
    {
        $equipe = Equipe::factory()->for($this->filialeA, 'filiale')->create();
        $responsable = $this->utilisateur($this->filialeA, 'responsable_commercial', $equipe);
        $membre = $this->utilisateur($this->filialeA, 'commercial', $equipe);
        $type = TypeActivite::factory()->for($this->filialeA, 'filiale')->create();

        Activite::factory()->for($this->filialeA, 'filiale')->for($type, 'typeActivite')->create([
            'auteur_id' => $membre->getKey(), 'date_heure' => Carbon::now(),
        ]);

        $reponse = $this->requeteAvec($responsable)
            ->getJson('/api/v1/suivi/tableaux-de-bord/commercial/frequence-activites?periode=semaine&commercial_id='.$membre->getKey());

        $reponse->assertOk();
        $reponse->assertJsonPath('commercial.id', $membre->getKey());
        $reponse->assertJsonPath('total_periode', 1);
    }

    public function test_commercial_qui_designe_un_collegue_recoit_403(): void
    {
        $alice = $this->utilisateur($this->filialeA, 'commercial');
        $bob = $this->utilisateur($this->filialeA, 'commercial');

        $this->requeteAvec($alice)
            ->getJson('/api/v1/suivi/tableaux-de-bord/commercial/frequence-activites?periode=semaine&commercial_id='.$bob->getKey())
            ->assertStatus(403);
    }

    public function test_periode_mois_couvre_tout_le_mois_civil_courant(): void
    {
        $alice = $this->utilisateur($this->filialeA, 'commercial');
        $type = TypeActivite::factory()->for($this->filialeA, 'filiale')->create();

        $premierJourDuMois = Carbon::now()->startOfMonth();
        $dernierJourDuMois = Carbon::now()->endOfMonth();

        // Une activite le premier jour du mois, une le dernier -> les DEUX
        // bornes doivent etre incluses.
        Activite::factory()->for($this->filialeA, 'filiale')->for($type, 'typeActivite')->create([
            'auteur_id' => $alice->getKey(), 'date_heure' => $premierJourDuMois->copy()->setTime(8, 0),
        ]);
        Activite::factory()->for($this->filialeA, 'filiale')->for($type, 'typeActivite')->create([
            'auteur_id' => $alice->getKey(), 'date_heure' => $dernierJourDuMois->copy()->setTime(18, 0),
        ]);

        $reponse = $this->requeteAvec($alice)
            ->getJson('/api/v1/suivi/tableaux-de-bord/commercial/frequence-activites?periode=mois');

        $reponse->assertOk();
        $reponse->assertJsonPath('periode.type', 'mois');
        $reponse->assertJsonPath('periode.du', $premierJourDuMois->toDateString());
        $reponse->assertJsonPath('periode.au', $dernierJourDuMois->toDateString());

        $jours = $reponse->json('jours');
        $this->assertCount((int) $premierJourDuMois->daysInMonth, $jours);

        $parDate = array_column($jours, null, 'date');
        $this->assertSame(1, $parDate[$premierJourDuMois->toDateString()]['total']);
        $this->assertSame(1, $parDate[$dernierJourDuMois->toDateString()]['total']);
        $reponse->assertJsonPath('total_periode', 2);
    }

    public function test_admin_groupe_avec_en_tete_valide_recoit_403(): void
    {
        $admin = Utilisateur::factory()->compteGroupe()->create();
        $admin->assignRole('admin_groupe');

        $this->requeteAvec($admin)
            ->withHeader('X-Filiale-Id', (string) $this->filialeA->getKey())
            ->getJson('/api/v1/suivi/tableaux-de-bord/commercial/frequence-activites?periode=semaine')
            ->assertStatus(403);
    }

    public function test_periode_absente_rend_422(): void
    {
        $alice = $this->utilisateur($this->filialeA, 'commercial');

        $this->requeteAvec($alice)
            ->getJson('/api/v1/suivi/tableaux-de-bord/commercial/frequence-activites')
            ->assertStatus(422);
    }

    public function test_periode_invalide_rend_422(): void
    {
        $alice = $this->utilisateur($this->filialeA, 'commercial');

        $this->requeteAvec($alice)
            ->getJson('/api/v1/suivi/tableaux-de-bord/commercial/frequence-activites?periode=annee')
            ->assertStatus(422);
    }

    public function test_sans_jeton_rend_401(): void
    {
        $this->getJson('/api/v1/suivi/tableaux-de-bord/commercial/frequence-activites?periode=semaine')
            ->assertStatus(401);
    }
}
