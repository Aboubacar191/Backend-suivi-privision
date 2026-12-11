<?php

namespace Tests\Feature\Suivi\Services;

use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Modules\Core\Exceptions\ConflitDonnees;
use Modules\Core\Exceptions\DonneeInvalideMetier;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Groupe;
use Modules\Core\Models\Piste;
use Modules\Core\Models\Tiers;
use Modules\Core\Models\Utilisateur;
use Modules\Suivi\Services\ActionSuivi;
use Tests\TestCase;

/**
 * ARCHI-L3 § AMB-L3-03 (arbitrage rendu, mission BACKEND-L3b) — une action
 * doit se rattacher a une piste OU une affectation, garde APPLICATIVE ET
 * garde DE BASE (migration 2026_09_17_000270).
 */
class ActionSuiviTest extends TestCase
{
    use RefreshDatabase;

    private Filiale $filiale;

    private Piste $piste;

    private Utilisateur $responsable;

    protected function setUp(): void
    {
        parent::setUp();

        $groupe = Groupe::factory()->create();
        $this->filiale = Filiale::factory()->for($groupe)->create();
        $tiers = Tiers::factory()->create(['filiale_id' => $this->filiale->getKey()]);
        $this->responsable = Utilisateur::factory()->create(['filiale_id' => $this->filiale->getKey()]);
        $this->piste = Piste::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'tiers_id' => $tiers->getKey(),
            'porteur_id' => $this->responsable->getKey(),
        ]);
    }

    public function test_creer_une_action_rattachee_a_une_piste(): void
    {
        $action = app(ActionSuivi::class)->creer([
            'piste_id' => $this->piste->getKey(),
            'libelle' => 'Relancer le prospect',
            'responsable_id' => $this->responsable->getKey(),
            'echeance' => now()->addWeek()->toDateString(),
        ], $this->responsable);

        $this->assertSame('a_faire', $action->statut);
        $this->assertSame(0, $action->nb_reports);
    }

    /**
     * Garde APPLICATIVE : le service refuse une action sans rattachement
     * avant meme d'atteindre la base.
     */
    public function test_le_service_refuse_une_action_sans_piste_ni_affectation(): void
    {
        $this->expectException(DonneeInvalideMetier::class);

        app(ActionSuivi::class)->creer([
            'libelle' => 'Action orpheline',
            'responsable_id' => $this->responsable->getKey(),
            'echeance' => now()->addWeek()->toDateString(),
        ], $this->responsable);
    }

    /**
     * PREUVE EXIGEE — AMB-L3-03 : la garde n'est plus SEULEMENT applicative.
     * Un INSERT direct (seeder, commande) qui contourne
     * Suivi\Services\ActionSuivi est desormais rejete PAR LA BASE
     * (chk_action_suivi_piste_ou_affectation, migration 2026_09_17_000270).
     */
    public function test_un_insert_direct_sans_piste_ni_affectation_est_rejete_par_le_check_de_base(): void
    {
        $this->expectException(QueryException::class);

        DB::table('suivi_action_suivi')->insert([
            'filiale_id' => $this->filiale->getKey(),
            'piste_id' => null,
            'affectation_id' => null,
            'libelle' => 'Contournement direct de la garde applicative',
            'responsable_id' => $this->responsable->getKey(),
            'echeance' => now()->addWeek()->toDateString(),
            'priorite' => 'normale',
            'statut' => 'a_faire',
            'nb_reports' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function test_reporter_incremente_nb_reports_et_change_lecheance(): void
    {
        $action = app(ActionSuivi::class)->creer([
            'piste_id' => $this->piste->getKey(),
            'libelle' => 'A reporter',
            'responsable_id' => $this->responsable->getKey(),
            'echeance' => now()->addDay()->toDateString(),
        ], $this->responsable);

        $nouvelleEcheance = now()->addWeek()->toDateString();
        $reportee = app(ActionSuivi::class)->reporter($action, $nouvelleEcheance, $this->responsable);

        $this->assertSame(1, $reportee->nb_reports);
        $this->assertSame($nouvelleEcheance, $reportee->echeance->toDateString());
    }

    public function test_une_action_deja_realisee_ne_peut_plus_etre_modifiee(): void
    {
        $action = app(ActionSuivi::class)->creer([
            'piste_id' => $this->piste->getKey(),
            'libelle' => 'A realiser',
            'responsable_id' => $this->responsable->getKey(),
            'echeance' => now()->addDay()->toDateString(),
        ], $this->responsable);

        app(ActionSuivi::class)->realiser($action, $this->responsable);

        try {
            app(ActionSuivi::class)->reporter($action, now()->addWeek()->toDateString(), $this->responsable);
            $this->fail('ConflitDonnees attendue.');
        } catch (ConflitDonnees $exception) {
            $this->assertSame('action_deja_realisee', $exception->codeMetier);
        }
    }

    public function test_annuler_exige_un_motif_et_change_le_statut(): void
    {
        $action = app(ActionSuivi::class)->creer([
            'piste_id' => $this->piste->getKey(),
            'libelle' => 'A annuler',
            'responsable_id' => $this->responsable->getKey(),
            'echeance' => now()->addDay()->toDateString(),
        ], $this->responsable);

        $annulee = app(ActionSuivi::class)->annuler($action, 'Compte perdu', $this->responsable);

        $this->assertSame('annulee', $annulee->statut);
        $this->assertSame('Compte perdu', $annulee->motif);
    }

    /**
     * ARB-L3-05 — troisieme branche de l'aiguillage du PATCH : libelle et
     * priorite s'ecrivent SANS toucher a l'echeance ni au nb_reports (ce
     * n'est pas un report, RG-12 ne s'applique pas ici).
     */
    public function test_modifier_ecrit_libelle_et_priorite_sans_toucher_a_lecheance(): void
    {
        $action = app(ActionSuivi::class)->creer([
            'piste_id' => $this->piste->getKey(),
            'libelle' => 'Libelle initial',
            'responsable_id' => $this->responsable->getKey(),
            'echeance' => now()->addWeek()->toDateString(),
            'priorite' => 'normale',
        ], $this->responsable);

        $echeanceInitiale = $action->echeance->toDateString();

        $modifiee = app(ActionSuivi::class)->modifier($action, [
            'libelle' => 'Libelle corrige',
            'priorite' => 'haute',
        ], $this->responsable);

        $this->assertSame('Libelle corrige', $modifiee->libelle);
        $this->assertSame('haute', $modifiee->priorite);
        $this->assertSame($echeanceInitiale, $modifiee->echeance->toDateString());
        $this->assertSame(0, $modifiee->nb_reports, 'modifier() n\'est pas un report : nb_reports reste inchange.');
        $this->assertSame('a_faire', $modifiee->statut, 'modifier() ne change pas le statut.');
    }

    /**
     * ARB-L3-05 — liste blanche : un champ absent du tableau $champs n'est
     * pas efface, il reste tel quel.
     */
    public function test_modifier_naffecte_pas_les_champs_absents_du_tableau(): void
    {
        $action = app(ActionSuivi::class)->creer([
            'piste_id' => $this->piste->getKey(),
            'libelle' => 'Libelle a conserver',
            'responsable_id' => $this->responsable->getKey(),
            'echeance' => now()->addWeek()->toDateString(),
            'priorite' => 'normale',
        ], $this->responsable);

        $modifiee = app(ActionSuivi::class)->modifier($action, ['priorite' => 'basse'], $this->responsable);

        $this->assertSame('Libelle a conserver', $modifiee->libelle);
        $this->assertSame('basse', $modifiee->priorite);
    }

    /**
     * Meme garde que reporter/realiser/annuler : une action TERMINALE ne se
     * modifie plus.
     */
    public function test_une_action_deja_realisee_ne_peut_plus_etre_modifiee_par_modifier(): void
    {
        $action = app(ActionSuivi::class)->creer([
            'piste_id' => $this->piste->getKey(),
            'libelle' => 'A realiser',
            'responsable_id' => $this->responsable->getKey(),
            'echeance' => now()->addDay()->toDateString(),
        ], $this->responsable);

        app(ActionSuivi::class)->realiser($action, $this->responsable);

        try {
            app(ActionSuivi::class)->modifier($action, ['libelle' => 'Trop tard'], $this->responsable);
            $this->fail('ConflitDonnees attendue.');
        } catch (ConflitDonnees $exception) {
            $this->assertSame('action_deja_realisee', $exception->codeMetier);
        }
    }
}
