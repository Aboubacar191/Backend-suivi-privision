<?php

namespace Tests\Feature\Suivi;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Modules\Core\Models\Activite;
use Modules\Core\Models\Equipe;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Groupe;
use Modules\Core\Models\ModuleFiliale;
use Modules\Core\Models\Piste;
use Modules\Core\Models\Tiers;
use Modules\Core\Models\TypeActivite;
use Modules\Core\Models\Utilisateur;
use Modules\Suivi\Models\ActionSuivi;
use Tests\Support\CreeLesRoles;
use Tests\TestCase;

/**
 * Decision LLM Council D2 (16/11/2026) — tests HTTP de GET /suivi/planning/semaine
 * (projection de lecture pure assemblant core_activite realisees et
 * suivi_action_suivi planifiees sur les 7 jours ISO lundi -> dimanche, sans
 * toucher a RG-10).
 */
class PlanningHebdomadaireHttpTest extends TestCase
{
    use CreeLesRoles;
    use RefreshDatabase;

    private Filiale $filiale;

    private Equipe $equipe;

    private Utilisateur $commercial;

    private Utilisateur $autreCommercial;

    private Utilisateur $responsable;

    protected function setUp(): void
    {
        parent::setUp();

        $this->creeLesRoles();

        $groupe = Groupe::factory()->create();
        $this->filiale = Filiale::factory()->for($groupe)->create();

        ModuleFiliale::query()->create(['filiale_id' => $this->filiale->getKey(), 'module' => 'suivi', 'actif' => true]);

        $this->equipe = Equipe::factory()->for($this->filiale, 'filiale')->create();

        $this->commercial = Utilisateur::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'equipe_id' => $this->equipe->getKey(),
        ]);
        $this->commercial->assignRole('commercial');

        $this->autreCommercial = Utilisateur::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
        ]);
        $this->autreCommercial->assignRole('commercial');

        $this->responsable = Utilisateur::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'equipe_id' => $this->equipe->getKey(),
        ]);
        $this->responsable->assignRole('responsable_commercial');
    }

    public function test_planning_semaine_assemble_activites_realisees_et_actions_planifiees_sur_sept_jours(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-11-18 14:00:00'));

        $tiers = Tiers::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'raison_sociale' => 'Client Beta',
        ]);
        $piste = Piste::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'tiers_id' => $tiers->getKey(),
            'porteur_id' => $this->commercial->getKey(),
            'intitule' => 'Projet ERP',
        ]);
        $type = TypeActivite::factory()->for($this->filiale, 'filiale')->create([
            'libelle' => 'Rendez-vous client',
        ]);

        // Mardi 2026-11-17 : activite realisee (passee, conforme RG-10)
        Activite::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'tiers_id' => $tiers->getKey(),
            'piste_id' => $piste->getKey(),
            'type_activite_id' => $type->getKey(),
            'auteur_id' => $this->commercial->getKey(),
            'date_heure' => Carbon::parse('2026-11-17 10:30:00'),
            'objet' => 'Atelier cadrage',
        ]);

        // Jeudi 2026-11-19 : action de suivi planifiee (future)
        ActionSuivi::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'piste_id' => $piste->getKey(),
            'responsable_id' => $this->commercial->getKey(),
            'libelle' => 'Envoyer chiffrage V1',
            'echeance' => '2026-11-19',
            'statut' => 'a_faire',
        ]);

        $jeton = $this->commercial->createToken('api')->plainTextToken;

        $reponse = $this->withHeader('Authorization', 'Bearer '.$jeton)
            ->getJson('/api/v1/suivi/planning/semaine?date=2026-11-18');

        $reponse->assertOk();
        $reponse->assertJsonPath('debut', '2026-11-16');
        $reponse->assertJsonPath('fin', '2026-11-22');
        $reponse->assertJsonCount(7, 'jours');

        // Mardi (index 1) : 1 activite realisee
        $reponse->assertJsonPath('jours.1.date', '2026-11-17');
        $reponse->assertJsonPath('jours.1.total_activites_realisees', 1);
        $reponse->assertJsonPath('jours.1.activites_realisees.0.objet', 'Atelier cadrage');

        // Jeudi (index 3) : 1 action planifiee
        $reponse->assertJsonPath('jours.3.date', '2026-11-19');
        $reponse->assertJsonPath('jours.3.total_actions_planifiees', 1);
        $reponse->assertJsonPath('jours.3.actions_planifiees.0.libelle', 'Envoyer chiffrage V1');

        Carbon::setTestNow();
    }

    public function test_un_commercial_ne_peut_pas_consulter_le_planning_dun_pair_mais_son_responsable_le_peut(): void
    {
        $jetonCommercial = $this->commercial->createToken('api')->plainTextToken;
        $jetonResponsable = $this->responsable->createToken('api')->plainTextToken;

        $this->withHeader('Authorization', 'Bearer '.$jetonCommercial)
            ->getJson('/api/v1/suivi/planning/semaine?commercial_id='.$this->autreCommercial->getKey())
            ->assertForbidden();

        $this->withHeader('Authorization', 'Bearer '.$jetonResponsable)
            ->getJson('/api/v1/suivi/planning/semaine?commercial_id='.$this->commercial->getKey())
            ->assertOk();
    }
}
