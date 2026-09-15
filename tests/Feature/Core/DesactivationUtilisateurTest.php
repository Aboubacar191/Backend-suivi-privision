<?php

namespace Tests\Feature\Core;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Core\Contracts\FournisseurComptesDetenus;
use Modules\Core\Contracts\FournisseurPortefeuillePistes;
use Modules\Core\Models\Utilisateur;
use Modules\Core\Services\DesactivationUtilisateur;
use Modules\Core\Services\Repli\ComptesDetenusIndisponibles;
use Modules\Core\Services\Repli\PortefeuillePistesIndisponible;
use Modules\Core\Services\Resultats\EtatVerification;
use Tests\TestCase;

/**
 * ARCHI-L1 § contrats_reportes.RG_23_et_EF_1_7, ADR-L1-07 — CA-20. Les 5
 * tests exigibles en L1 y figurent tous.
 */
class DesactivationUtilisateurTest extends TestCase
{
    use RefreshDatabase;

    // 1. Le repli par defaut rend null pour les trois methodes.
    public function test_les_replis_par_defaut_rendent_null(): void
    {
        $portefeuille = new PortefeuillePistesIndisponible;
        $comptes = new ComptesDetenusIndisponibles;

        $this->assertNull($portefeuille->pistesActivesDe(1));
        $this->assertNull($portefeuille->transfererPistesActives(1, [2 => 1]));
        $this->assertNull($comptes->comptesDetenusPar(1));
    }

    // 2 et 3. Avec les replis par defaut (lies dans CoreServiceProvider), le
    // service rend Indetermine ET desactive quand meme (CA-20), avec
    // avertissements portant le code RG-23.
    public function test_avec_replis_par_defaut_la_desactivation_aboutit_indeterminee(): void
    {
        $cible = Utilisateur::factory()->create();
        $auteur = Utilisateur::factory()->create();

        $resultat = app(DesactivationUtilisateur::class)->desactiver($cible, $auteur, '127.0.0.1');

        $this->assertSame(EtatVerification::Indetermine, $resultat->etat);
        $this->assertSame('indisponible', $resultat->verifications['pistes_actives']);
        $this->assertSame('indisponible', $resultat->verifications['comptes_detenus']);
        $this->assertNotEmpty($resultat->avertissements);
        $this->assertSame('RG-23', $resultat->avertissements[0]['code']);

        $this->assertFalse($cible->refresh()->actif);
        $this->assertDatabaseHas('core.journal_audit', [
            'action' => 'desactivation_utilisateur',
            'objet_id' => $cible->getKey(),
        ]);
    }

    // 4. Avec un fournisseur double rendant 3, le service rend Bloquant et
    // NE desactive PAS.
    public function test_fournisseur_rendant_un_engagement_bloque_la_desactivation(): void
    {
        $this->app->bind(FournisseurPortefeuillePistes::class, function () {
            return new class implements FournisseurPortefeuillePistes
            {
                public function pistesActivesDe(int $utilisateurId): int
                {
                    return 3;
                }

                public function transfererPistesActives(int $source, array $repartition): ?int
                {
                    return null;
                }
            };
        });

        $cible = Utilisateur::factory()->create();
        $auteur = Utilisateur::factory()->create();

        $resultat = app(DesactivationUtilisateur::class)->desactiver($cible, $auteur, '127.0.0.1');

        $this->assertSame(EtatVerification::Bloquant, $resultat->etat);
        $this->assertSame('bloquant', $resultat->verifications['pistes_actives']);
        $this->assertTrue($cible->refresh()->actif, 'un utilisateur bloquant RG-23 reste actif');
    }

    // 5. Avec un fournisseur double rendant 0, la desactivation aboutit SANS
    // avertissement (distingue 0 de null).
    public function test_fournisseur_rendant_zero_desactive_sans_avertissement(): void
    {
        $this->app->bind(FournisseurPortefeuillePistes::class, function () {
            return new class implements FournisseurPortefeuillePistes
            {
                public function pistesActivesDe(int $utilisateurId): int
                {
                    return 0;
                }

                public function transfererPistesActives(int $source, array $repartition): int
                {
                    return 0;
                }
            };
        });
        $this->app->bind(FournisseurComptesDetenus::class, function () {
            return new class implements FournisseurComptesDetenus
            {
                public function comptesDetenusPar(int $utilisateurId): int
                {
                    return 0;
                }
            };
        });

        $cible = Utilisateur::factory()->create();
        $auteur = Utilisateur::factory()->create();

        $resultat = app(DesactivationUtilisateur::class)->desactiver($cible, $auteur, '127.0.0.1');

        $this->assertSame(EtatVerification::Conforme, $resultat->etat);
        $this->assertSame([], $resultat->avertissements);
        $this->assertFalse($cible->refresh()->actif);
    }

    // ADR-L1-08 couche 1 : la desactivation purge immediatement les jetons
    // Sanctum existants.
    public function test_la_desactivation_purge_les_jetons_existants(): void
    {
        $cible = Utilisateur::factory()->create();
        $auteur = Utilisateur::factory()->create();
        $cible->createToken('api');

        $this->assertSame(1, $cible->tokens()->count());

        app(DesactivationUtilisateur::class)->desactiver($cible, $auteur, '127.0.0.1');

        $this->assertSame(0, $cible->tokens()->count());
    }
}
