<?php

namespace Tests\Feature\Core;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Modules\Core\Models\Equipe;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Groupe;
use Modules\Core\Models\OrigineContact;
use Modules\Core\Models\PerimetreSupervision;
use Modules\Core\Models\Utilisateur;
use Tests\Support\CreeLesRoles;
use Tests\Support\PolicyTemoinCommerciale;
use Tests\TestCase;

/**
 * ARCHI-L1 § matrice_droits_L1 (CDC § 6, recopiee). CA-19, CA-20 (volet
 * structure), et les « consequences a ne pas deviner » explicitement
 * signalees par le contrat.
 */
class PoliciesMatriceTest extends TestCase
{
    use CreeLesRoles;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->creeLesRoles();
    }

    // « dg_filiale NE CREE PAS d'equipe ni d'utilisateur : lecture seule. »
    // ETENDU le 21/10/2026 (decision utilisateur, docs/decisions.md) :
    // dg_filiale PEUT desormais creer une equipe (perimetre borne, verifie
    // dans Modules\Core\Services\ServiceEquipe, pas ici) ; update()/
    // archiver() restent INCHANGES, toujours refuses a dg_filiale.
    public function test_dg_filiale_lit_et_cree_mais_ne_modifie_ni_narchive_une_equipe(): void
    {
        $groupe = Groupe::factory()->create();
        $filiale = Filiale::factory()->for($groupe)->create();
        $dg = Utilisateur::factory()->for($filiale, 'filiale')->create();
        $dg->assignRole('dg_filiale');
        $equipe = Equipe::factory()->for($filiale, 'filiale')->create();

        $this->assertTrue(Gate::forUser($dg)->allows('view', $equipe));
        $this->assertTrue(Gate::forUser($dg)->allows('create', Equipe::class));
        $this->assertFalse(Gate::forUser($dg)->allows('update', $equipe));
        $this->assertFalse(Gate::forUser($dg)->allows('archiver', $equipe));
    }

    // « Seul admin_groupe a C L M A » sur groupe/filiale/equipe.
    public function test_seul_admin_groupe_cree_une_equipe(): void
    {
        $groupe = Groupe::factory()->create();
        $filiale = Filiale::factory()->for($groupe)->create();
        $admin = Utilisateur::factory()->compteGroupe()->create();
        $admin->assignRole('admin_groupe');

        $this->assertTrue(Gate::forUser($admin)->allows('create', Equipe::class));
    }

    // « dirigeant_groupe n'a AUCUN acces aux utilisateurs, meme dans son
    // perimetre. GET /utilisateurs lui renvoie 403. »
    public function test_dirigeant_groupe_na_aucun_acces_aux_utilisateurs(): void
    {
        $groupe = Groupe::factory()->create();
        $filiale = Filiale::factory()->for($groupe)->create();

        $dirigeant = Utilisateur::factory()->compteGroupe()->create();
        $dirigeant->assignRole('dirigeant_groupe');
        $admin = Utilisateur::factory()->compteGroupe()->create();

        PerimetreSupervision::query()->create([
            'utilisateur_id' => $dirigeant->getKey(),
            'filiale_id' => $filiale->getKey(),
            'attribue_par' => $admin->getKey(),
            'attribue_at' => now(),
        ]);

        $cible = Utilisateur::factory()->for($filiale, 'filiale')->create();

        $this->assertFalse(Gate::forUser($dirigeant)->allows('viewAny', Utilisateur::class));
        $this->assertFalse(Gate::forUser($dirigeant)->allows('view', $cible));
    }

    // admin_groupe : C L M A sur les utilisateurs.
    public function test_admin_groupe_gere_les_utilisateurs(): void
    {
        $groupe = Groupe::factory()->create();
        $filiale = Filiale::factory()->for($groupe)->create();
        $admin = Utilisateur::factory()->compteGroupe()->create();
        $admin->assignRole('admin_groupe');
        $cible = Utilisateur::factory()->for($filiale, 'filiale')->create();

        $this->assertTrue(Gate::forUser($admin)->allows('viewAny', Utilisateur::class));
        $this->assertTrue(Gate::forUser($admin)->allows('view', $cible));
        $this->assertTrue(Gate::forUser($admin)->allows('create', Utilisateur::class));
        $this->assertTrue(Gate::forUser($admin)->allows('desactiver', $cible));
    }

    // responsable_commercial : L (son equipe) uniquement.
    public function test_responsable_commercial_voit_son_equipe_pas_une_autre(): void
    {
        $groupe = Groupe::factory()->create();
        $filiale = Filiale::factory()->for($groupe)->create();
        $equipeA = Equipe::factory()->for($filiale, 'filiale')->create();
        $equipeB = Equipe::factory()->for($filiale, 'filiale')->create();

        $responsable = Utilisateur::factory()->for($filiale, 'filiale')->create(['equipe_id' => $equipeA->getKey()]);
        $responsable->assignRole('responsable_commercial');

        $membreA = Utilisateur::factory()->for($filiale, 'filiale')->create(['equipe_id' => $equipeA->getKey()]);
        $membreB = Utilisateur::factory()->for($filiale, 'filiale')->create(['equipe_id' => $equipeB->getKey()]);

        $this->assertTrue(Gate::forUser($responsable)->allows('view', $membreA));
        $this->assertFalse(Gate::forUser($responsable)->allows('view', $membreB));
    }

    // « dirigeant_groupe lit SON perimetre et seulement le sien. »
    public function test_dirigeant_groupe_ne_voit_que_son_propre_perimetre(): void
    {
        $groupe = Groupe::factory()->create();
        $filiale = Filiale::factory()->for($groupe)->create();

        $dirigeantA = Utilisateur::factory()->compteGroupe()->create();
        $dirigeantA->assignRole('dirigeant_groupe');
        $dirigeantB = Utilisateur::factory()->compteGroupe()->create();
        $dirigeantB->assignRole('dirigeant_groupe');
        $admin = Utilisateur::factory()->compteGroupe()->create();

        PerimetreSupervision::query()->create([
            'utilisateur_id' => $dirigeantA->getKey(),
            'filiale_id' => $filiale->getKey(),
            'attribue_par' => $admin->getKey(),
            'attribue_at' => now(),
        ]);

        $this->assertTrue(Gate::forUser($dirigeantA)->allows('voirPerimetre', $dirigeantA));
        $this->assertFalse(Gate::forUser($dirigeantA)->allows('voirPerimetre', $dirigeantB));
    }

    // CA-23 : responsable_commercial cree/modifie/reordonne/desactive un
    // referentiel de SA filiale uniquement ; commercial lit sans creer.
    public function test_commercial_lit_les_referentiels_mais_ne_cree_rien(): void
    {
        $groupe = Groupe::factory()->create();
        $filiale = Filiale::factory()->for($groupe)->create();
        $commercial = Utilisateur::factory()->for($filiale, 'filiale')->create();
        $commercial->assignRole('commercial');
        $ligne = OrigineContact::factory()->for($filiale, 'filiale')->create();

        $this->assertTrue(Gate::forUser($commercial)->allows('view', $ligne));
        $this->assertFalse(Gate::forUser($commercial)->allows('create', OrigineContact::class));
        $this->assertFalse(Gate::forUser($commercial)->allows('update', $ligne));
    }

    public function test_responsable_commercial_gere_les_referentiels_de_sa_filiale(): void
    {
        $groupe = Groupe::factory()->create();
        $filiale = Filiale::factory()->for($groupe)->create();
        $responsable = Utilisateur::factory()->for($filiale, 'filiale')->create();
        $responsable->assignRole('responsable_commercial');
        $ligne = OrigineContact::factory()->for($filiale, 'filiale')->create();

        $this->assertTrue(Gate::forUser($responsable)->allows('create', OrigineContact::class));
        $this->assertTrue(Gate::forUser($responsable)->allows('update', $ligne));
    }

    public function test_admin_groupe_gere_les_referentiels_de_nimporte_quelle_filiale(): void
    {
        $groupe = Groupe::factory()->create();
        $filiale = Filiale::factory()->for($groupe)->create();
        $admin = Utilisateur::factory()->compteGroupe()->create();
        $admin->assignRole('admin_groupe');
        $ligne = OrigineContact::factory()->for($filiale, 'filiale')->create();

        $this->assertTrue(Gate::forUser($admin)->allows('create', OrigineContact::class));
        $this->assertTrue(Gate::forUser($admin)->allows('update', $ligne));
    }

    // CA-19 volet L1 (a) — admin_groupe accede bien a la structure.
    public function test_ca19_admin_groupe_accede_a_la_structure(): void
    {
        $groupe = Groupe::factory()->create();
        $filiale = Filiale::factory()->for($groupe)->create();
        $admin = Utilisateur::factory()->compteGroupe()->create();
        $admin->assignRole('admin_groupe');

        $this->assertTrue(Gate::forUser($admin)->allows('view', $groupe));
        $this->assertTrue(Gate::forUser($admin)->allows('view', $filiale));
        $this->assertTrue(Gate::forUser($admin)->allows('create', Equipe::class));
        $this->assertTrue(Gate::forUser($admin)->allows('viewAny', Utilisateur::class));
    }

    // ARCHI-L1-ADDENDUM, ADR-L1-11 — conventions.strategie_tests
    // .test_discriminant, PERMANENT (remplace
    // tests/Feature/QA/AuditL1Test::test_ca19_admin_groupe_et_cumul,
    // instrumentation d'audit destinee a etre retiree une fois l'anomalie
    // fermee). Compte cumulant admin_groupe + dirigeant_groupe,
    // perimetre_supervision = [filiale A] SEULE, un objet commercial en A
    // et un en B : true sur A, FALSE sur B — c'est ce second cas qui
    // distingue une branche de match ('admin_groupe' => false) d'un return
    // anticipe (qui aurait aussi donne false sur A, masquant le defaut).
    // Complete par son miroir : admin_groupe SEUL -> false sur A et B.
    public function test_ca19_cumul_admin_et_dirigeant_groupe_accede_au_titre_de_dirigeant(): void
    {
        $groupe = Groupe::factory()->create();
        $filialeA = Filiale::factory()->for($groupe)->create();
        $filialeB = Filiale::factory()->for($groupe)->create();

        $adminSeul = Utilisateur::factory()->compteGroupe()->create();
        $adminSeul->assignRole('admin_groupe');

        $cumul = Utilisateur::factory()->compteGroupe()->create();
        $cumul->assignRole(['admin_groupe', 'dirigeant_groupe']);
        $attributeur = Utilisateur::factory()->compteGroupe()->create();

        PerimetreSupervision::query()->create([
            'utilisateur_id' => $cumul->getKey(),
            'filiale_id' => $filialeA->getKey(),
            'attribue_par' => $attributeur->getKey(),
            'attribue_at' => now(),
        ]);

        $temoin = new PolicyTemoinCommerciale;

        $this->assertFalse(
            $temoin->view($adminSeul, $filialeA->getKey()),
            'admin_groupe SEUL ne doit avoir AUCUN acces au contenu commercial (CA-19).'
        );
        $this->assertFalse(
            $temoin->view($adminSeul, $filialeB->getKey()),
            'admin_groupe SEUL ne doit avoir AUCUN acces au contenu commercial (CA-19), quelle que soit la filiale.'
        );
        $this->assertTrue(
            $temoin->view($cumul, $filialeA->getKey()),
            'Le cumul admin_groupe + dirigeant_groupe doit acceder au titre de dirigeant_groupe, DANS son perimetre (conventions.roles_cumules).'
        );
        $this->assertFalse(
            $temoin->view($cumul, $filialeB->getKey()),
            'CA-19 cumul : acces hors du perimetre de supervision (filiale B non couverte par perimetre_supervision).'
        );
    }
}
