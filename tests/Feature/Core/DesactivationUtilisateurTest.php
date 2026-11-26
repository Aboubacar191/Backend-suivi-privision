<?php

namespace Tests\Feature\Core;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Core\Contracts\FournisseurComptesDetenus;
use Modules\Core\Contracts\FournisseurPortefeuillePistes;
use Modules\Core\Models\Piste;
use Modules\Core\Models\Utilisateur;
use Modules\Core\Services\DesactivationUtilisateur;
use Modules\Core\Services\Repli\ComptesDetenusIndisponibles;
use Modules\Core\Services\Repli\PortefeuillePistesIndisponible;
use Modules\Core\Services\Resultats\EtatVerification;
use Modules\Suivi\Models\AffectationCompte;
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

    // 2 et 3. ARCHI-L3 § ADR-L3-07, puis correctif audit-UX F-11 — les DEUX
    // contrats sont maintenant lies a leur implementation REELLE (
    // Modules\Suivi\Services\ComptesDetenus depuis ADR-L3-07,
    // Modules\Core\Services\PortefeuillePistes depuis F-11) : une cible
    // sans aucun engagement rend desormais les DEUX verifications CONFORMES,
    // plus aucune n'est INDISPONIBLE. Avant F-11, pistes_actives restait
    // « indisponible » indefiniment (PortefeuillePistesIndisponible n'avait
    // jamais ete remplace malgre core_piste existant depuis L2) : RG-23
    // etait donc TOUJOURS contournable via ce defaut, pas seulement
    // observable sur une cible chargee — voir
    // test_un_porteur_de_piste_active_bloque_la_desactivation() ci-dessous
    // pour la preuve que la verification fonctionne reellement desormais.
    public function test_avec_implementations_reelles_la_desactivation_aboutit_conforme(): void
    {
        $cible = Utilisateur::factory()->create();
        $auteur = Utilisateur::factory()->create();

        $resultat = app(DesactivationUtilisateur::class)->desactiver($cible, $auteur, '127.0.0.1');

        $this->assertSame(EtatVerification::Conforme, $resultat->etat);
        $this->assertSame('conforme', $resultat->verifications['pistes_actives']);
        $this->assertSame('conforme', $resultat->verifications['comptes_detenus']);
        $this->assertSame([], $resultat->avertissements);

        $this->assertFalse($cible->refresh()->actif);
        $this->assertDatabaseHas('core_journal_audit', [
            'action' => 'desactivation_utilisateur',
            'objet_id' => $cible->getKey(),
        ]);
    }

    // Correctif audit-UX F-11 — PREUVE DIRECTE DU DEFAUT REPRODUIT EN AUDIT :
    // un commercial porteur d'une piste active NON archivee, statut non
    // terminal, voyait sa desactivation ABOUTIR malgre RG-23 (repli
    // PortefeuillePistesIndisponible jamais remplace). Avec
    // Modules\Core\Services\PortefeuillePistes reellement lie, la
    // verification devient Bloquant et la cible reste active.
    public function test_un_porteur_de_piste_active_bloque_la_desactivation(): void
    {
        $cible = Utilisateur::factory()->create();
        $auteur = Utilisateur::factory()->create();

        Piste::factory()->create([
            'filiale_id' => $cible->filiale_id,
            'porteur_id' => $cible->getKey(),
            'statut' => 'en_cours',
            'archive' => false,
        ]);

        $resultat = app(DesactivationUtilisateur::class)->desactiver($cible, $auteur, '127.0.0.1');

        $this->assertSame(EtatVerification::Bloquant, $resultat->etat);
        $this->assertSame('bloquant', $resultat->verifications['pistes_actives']);
        $this->assertTrue($cible->refresh()->actif, 'un porteur de piste active reste actif (RG-23).');
    }

    // Correctif audit-UX F-11 — symetrique du test precedent : une piste
    // archivee, ou dans un statut terminal (gagnee/perdue/abandonnee), ne
    // bloque plus rien — meme definition d'« active » que
    // Services\ServicePiste::verifierPisteReaffectable().
    public function test_un_porteur_de_piste_cloturee_ne_bloque_plus_la_desactivation(): void
    {
        $cible = Utilisateur::factory()->create();
        $auteur = Utilisateur::factory()->create();

        Piste::factory()->create([
            'filiale_id' => $cible->filiale_id,
            'porteur_id' => $cible->getKey(),
            'statut' => 'gagnee',
            'archive' => false,
        ]);

        $resultat = app(DesactivationUtilisateur::class)->desactiver($cible, $auteur, '127.0.0.1');

        $this->assertSame('conforme', $resultat->verifications['pistes_actives']);
        $this->assertNotSame(EtatVerification::Bloquant, $resultat->etat);
        $this->assertFalse($cible->refresh()->actif);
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

    // ARCHI-L3 § ADR-L3-07 — bout en bout : une affectation ACTIVE bloque la
    // desactivation (RG-23 devient VRAIE sur son second volet), une
    // affectation CLOTUREE ne bloque plus rien.
    public function test_un_titulaire_de_compte_actif_bloque_la_desactivation(): void
    {
        $cible = Utilisateur::factory()->create();
        $auteur = Utilisateur::factory()->create();

        AffectationCompte::factory()->create([
            'commercial_id' => $cible->getKey(),
            'affecte_par' => $auteur->getKey(),
            'statut' => 'affectee',
        ]);

        $resultat = app(DesactivationUtilisateur::class)->desactiver($cible, $auteur, '127.0.0.1');

        $this->assertSame(EtatVerification::Bloquant, $resultat->etat);
        $this->assertSame('bloquant', $resultat->verifications['comptes_detenus']);
        $this->assertTrue($cible->refresh()->actif, 'un titulaire de compte actif reste actif (RG-23).');
    }

    public function test_un_titulaire_de_compte_cloture_ne_bloque_plus_la_desactivation(): void
    {
        $cible = Utilisateur::factory()->create();
        $auteur = Utilisateur::factory()->create();

        AffectationCompte::factory()->create([
            'commercial_id' => $cible->getKey(),
            'affecte_par' => $auteur->getKey(),
            'statut' => 'cloturee_succes',
            'cloture_at' => now(),
        ]);

        $resultat = app(DesactivationUtilisateur::class)->desactiver($cible, $auteur, '127.0.0.1');

        // Depuis le correctif audit-UX F-11, pistes_actives resout aussi
        // reellement (0, aucune piste creee ici) : les deux verifications
        // sont CONFORMES et la desactivation ABOUTIT sans aucun avertissement.
        $this->assertSame('conforme', $resultat->verifications['comptes_detenus']);
        $this->assertSame('conforme', $resultat->verifications['pistes_actives']);
        $this->assertSame(EtatVerification::Conforme, $resultat->etat);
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
