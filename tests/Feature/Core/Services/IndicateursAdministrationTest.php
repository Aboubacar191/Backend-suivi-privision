<?php

namespace Tests\Feature\Core\Services;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Modules\Core\Exceptions\EchecAuthentification;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Groupe;
use Modules\Core\Models\JournalAudit;
use Modules\Core\Models\ModuleFiliale;
use Modules\Core\Models\Utilisateur;
use Modules\Core\Services\Authentification;
use Modules\Core\Services\IndicateursAdministration;
use Tests\Support\CreeLesRoles;
use Tests\TestCase;

/**
 * Mission dev-backend (ecrans admin_groupe /filiales-groupe et
 * /utilisateurs, 15/10/2026, docs/decisions.md).
 */
class IndicateursAdministrationTest extends TestCase
{
    use CreeLesRoles;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->creeLesRoles();
    }

    public function test_statistiques_par_filiale_comptabilise_la_repartition_des_roles_et_les_modules(): void
    {
        $groupe = Groupe::factory()->create();
        $filialeA = Filiale::factory()->for($groupe)->create();
        $filialeB = Filiale::factory()->for($groupe)->create();

        $dgA = Utilisateur::factory()->for($filialeA, 'filiale')->create();
        $dgA->assignRole('dg_filiale');
        $respA = Utilisateur::factory()->for($filialeA, 'filiale')->create();
        $respA->assignRole('responsable_commercial');
        Utilisateur::factory()->for($filialeA, 'filiale')->count(3)->create()->each(fn (Utilisateur $u) => $u->assignRole('commercial'));
        // Un commercial INACTIF compte quand meme (MEME DEFINITION QUE
        // LigneConsolidationSuivi.commerciaux, aucun filtre actif).
        $commercialInactif = Utilisateur::factory()->for($filialeA, 'filiale')->inactif()->create();
        $commercialInactif->assignRole('commercial');

        Utilisateur::factory()->for($filialeB, 'filiale')->create()->assignRole('commercial');

        ModuleFiliale::query()->create(['filiale_id' => $filialeA->getKey(), 'module' => 'suivi', 'actif' => true]);
        ModuleFiliale::query()->create(['filiale_id' => $filialeA->getKey(), 'module' => 'pilotage', 'actif' => false]);
        // Filiale B : aucune ligne core_module_filiale -> les deux modules
        // doivent rendre false (RGL1-02, ligne absente = inactif).

        $resultat = app(IndicateursAdministration::class)->statistiquesParFiliale([$filialeA->getKey(), $filialeB->getKey()]);

        $this->assertSame(4, $resultat[$filialeA->getKey()]['commerciaux']);
        $this->assertSame(['dg' => 1, 'responsable' => 1, 'commercial' => 4], $resultat[$filialeA->getKey()]['repartition_roles']);
        $this->assertSame(['crm' => true, 'pilocom' => false], $resultat[$filialeA->getKey()]['modules']);

        $this->assertSame(1, $resultat[$filialeB->getKey()]['commerciaux']);
        $this->assertSame(['dg' => 0, 'responsable' => 0, 'commercial' => 1], $resultat[$filialeB->getKey()]['repartition_roles']);
        $this->assertSame(['crm' => false, 'pilocom' => false], $resultat[$filialeB->getKey()]['modules']);
    }

    public function test_statistiques_par_filiale_rend_la_derniere_connexion_la_plus_recente(): void
    {
        $groupe = Groupe::factory()->create();
        $filiale = Filiale::factory()->for($groupe)->create();

        Utilisateur::factory()->for($filiale, 'filiale')->create(['derniere_connexion_at' => now()->subDays(10)]);
        Utilisateur::factory()->for($filiale, 'filiale')->create(['derniere_connexion_at' => now()->subHour()]);
        Utilisateur::factory()->for($filiale, 'filiale')->create(['derniere_connexion_at' => null]);

        $resultat = app(IndicateursAdministration::class)->statistiquesParFiliale([$filiale->getKey()]);

        $this->assertNotNull($resultat[$filiale->getKey()]['derniere_connexion_at']);
        $this->assertSame(
            now()->subHour()->toDateString(),
            Carbon::parse($resultat[$filiale->getKey()]['derniere_connexion_at'])->toDateString(),
        );
    }

    public function test_statistiques_par_filiale_rend_null_quand_aucun_utilisateur_ne_sest_jamais_connecte(): void
    {
        $groupe = Groupe::factory()->create();
        $filiale = Filiale::factory()->for($groupe)->create();
        Utilisateur::factory()->for($filiale, 'filiale')->create(['derniere_connexion_at' => null]);

        $resultat = app(IndicateursAdministration::class)->statistiquesParFiliale([$filiale->getKey()]);

        $this->assertNull($resultat[$filiale->getKey()]['derniere_connexion_at']);
    }

    // ET-P03 — nombre de requetes BORNE, jamais proportionnel au nombre de
    // filiales de la page courante.
    public function test_statistiques_par_filiale_execute_un_nombre_borne_de_requetes(): void
    {
        $groupe = Groupe::factory()->create();
        $filiales = Filiale::factory()->for($groupe)->count(8)->create();
        foreach ($filiales as $filiale) {
            Utilisateur::factory()->for($filiale, 'filiale')->count(2)->create()->each(fn (Utilisateur $u) => $u->assignRole('commercial'));
        }

        DB::enableQueryLog();
        app(IndicateursAdministration::class)->statistiquesParFiliale($filiales->pluck('id')->all());
        $nombreRequetes = count(DB::getQueryLog());
        DB::disableQueryLog();

        // Cinq requetes groupees attendues (trois comptages de roles, un
        // comptage de modules, un MAX(derniere_connexion_at)) : la borne
        // laisse une marge, mais exclut categoriquement une requete par
        // filiale (8 filiales -> au moins 8 requetes supplementaires si
        // c'etait le cas).
        $this->assertLessThan(10, $nombreRequetes, 'statistiquesParFiliale() ne doit jamais executer une requete par filiale (ET-P03).');
    }

    public function test_bandeau_groupe_compte_les_connexions_et_echecs_des_trente_derniers_jours(): void
    {
        $groupe = Groupe::factory()->create();
        $filiale = Filiale::factory()->for($groupe)->create();
        $utilisateur = Utilisateur::factory()->for($filiale, 'filiale')->create();

        JournalAudit::query()->create(['utilisateur_id' => $utilisateur->getKey(), 'action' => 'connexion', 'date' => now()->subDays(5)]);
        JournalAudit::query()->create(['utilisateur_id' => $utilisateur->getKey(), 'action' => 'connexion', 'date' => now()->subDays(40)]);
        JournalAudit::query()->create(['utilisateur_id' => $utilisateur->getKey(), 'action' => 'echec_connexion', 'date' => now()->subDays(2)]);
        JournalAudit::query()->create(['utilisateur_id' => null, 'action' => 'echec_connexion', 'date' => now()->subDays(45)]);

        $resultat = app(IndicateursAdministration::class)->bandeauGroupe();

        $this->assertSame(1, $resultat['connexions_30_jours']);
        $this->assertSame(1, $resultat['echecs_connexion_30_jours']);
    }

    public function test_bandeau_groupe_compte_les_comptes_verrouilles(): void
    {
        $utilisateur = Utilisateur::factory()->create();

        for ($i = 0; $i < 5; $i++) {
            try {
                app(Authentification::class)->connecter($utilisateur->email, 'faux', '127.0.0.1');
            } catch (EchecAuthentification) {
                // attendu
            }
        }

        // Un second compte, jamais en echec : ne doit pas etre compte.
        Utilisateur::factory()->create();

        $resultat = app(IndicateursAdministration::class)->bandeauGroupe();

        $this->assertSame(1, $resultat['comptes_verrouilles']);
    }

    public function test_bandeau_utilisateurs_calcule_le_pourcentage_de_deux_facteurs_parmi_les_roles_sensibles(): void
    {
        $admin = Utilisateur::factory()->compteGroupe()->create(['deux_facteurs' => true]);
        $admin->assignRole('admin_groupe');

        $dirigeant = Utilisateur::factory()->compteGroupe()->create(['deux_facteurs' => false]);
        $dirigeant->assignRole('dirigeant_groupe');

        $groupe = Groupe::factory()->create();
        $filiale = Filiale::factory()->for($groupe)->create();

        $dg = Utilisateur::factory()->for($filiale, 'filiale')->create(['deux_facteurs' => true]);
        $dg->assignRole('dg_filiale');

        // Role sensible cumule avec commercial : compte comme SENSIBLE,
        // jamais comme "commercial sans deux facteurs".
        $responsableCommercial = Utilisateur::factory()->for($filiale, 'filiale')->create(['deux_facteurs' => false]);
        $responsableCommercial->assignRole(['responsable_commercial', 'commercial']);

        $commercialAvec2fa = Utilisateur::factory()->for($filiale, 'filiale')->create(['deux_facteurs' => true]);
        $commercialAvec2fa->assignRole('commercial');
        $commercialSans2fa = Utilisateur::factory()->for($filiale, 'filiale')->create(['deux_facteurs' => false]);
        $commercialSans2fa->assignRole('commercial');

        // Compte inactif : exclu de tous les comptages.
        $inactif = Utilisateur::factory()->for($filiale, 'filiale')->inactif()->create(['deux_facteurs' => false]);
        $inactif->assignRole('commercial');

        $resultat = app(IndicateursAdministration::class)->bandeauUtilisateurs();

        // Quatre comptes sensibles actifs (admin, dirigeant, dg, le
        // responsable_commercial cumule) : deux avec deux_facteurs=true.
        $this->assertSame(4, $resultat['deux_facteurs']['denominateur']);
        $this->assertSame(2, $resultat['deux_facteurs']['numerateur']);
        $this->assertSame('0.5000', $resultat['deux_facteurs']['valeur']);

        // Deux commerciaux PURS actifs (sans role sensible cumule) : un
        // seul sans deux facteurs.
        $this->assertSame(1, $resultat['commerciaux_sans_deux_facteurs']);
    }

    public function test_bandeau_utilisateurs_rend_un_pourcentage_nul_quand_aucun_role_sensible_nexiste(): void
    {
        $commercial = Utilisateur::factory()->create();
        $commercial->assignRole('commercial');

        $resultat = app(IndicateursAdministration::class)->bandeauUtilisateurs();

        $this->assertNull($resultat['deux_facteurs']['valeur']);
        $this->assertSame(0, $resultat['deux_facteurs']['numerateur']);
        $this->assertSame(0, $resultat['deux_facteurs']['denominateur']);
    }
}
