<?php

namespace Tests\Feature\Suivi\Services;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Core\Contracts\ResolveurParametreFiliale;
use Modules\Core\Models\Activite;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Groupe;
use Modules\Core\Models\Tiers;
use Modules\Core\Models\Utilisateur;
use Modules\Suivi\Models\ActionSuivi;
use Modules\Suivi\Models\AffectationCompte;
use Modules\Suivi\Services\ChargePortefeuille;
use Tests\TestCase;

/**
 * ARB-L3-03 — GET /suivi/portefeuilles/charge, docs/api.md ligne 88. Quatre
 * indicateurs, UNE seule agregation groupee par table source, jamais une
 * requete par commercial.
 */
class ChargePortefeuilleTest extends TestCase
{
    use RefreshDatabase;

    private Filiale $filiale;

    protected function setUp(): void
    {
        parent::setUp();

        $groupe = Groupe::factory()->create();
        $this->filiale = Filiale::factory()->for($groupe)->create();
    }

    /**
     * comptes_actifs, montant_potentiel_total et comptes_non_travailles pour
     * UN commercial : deux affectations ACTIVES, l'une avec une activite
     * RECENTE (travaillee), l'autre SANS AUCUNE activite (non travaillee,
     * defaut 15 jours, docs/schema-donnees.md ligne 157).
     */
    public function test_indicateurs_derives_des_affectations_actives(): void
    {
        $commercial = Utilisateur::factory()->create(['filiale_id' => $this->filiale->getKey()]);

        $tiersTravaille = Tiers::factory()->create(['filiale_id' => $this->filiale->getKey()]);
        AffectationCompte::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'tiers_id' => $tiersTravaille->getKey(),
            'commercial_id' => $commercial->getKey(),
            'montant_potentiel' => 1_000_000,
            'statut' => 'affectee',
        ]);
        Activite::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'tiers_id' => $tiersTravaille->getKey(),
            'date_heure' => now()->subDays(2),
        ]);

        $tiersNonTravaille = Tiers::factory()->create(['filiale_id' => $this->filiale->getKey()]);
        AffectationCompte::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'tiers_id' => $tiersNonTravaille->getKey(),
            'commercial_id' => $commercial->getKey(),
            'montant_potentiel' => 500_000,
            'statut' => 'en_prospection',
        ]);
        Activite::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'tiers_id' => $tiersNonTravaille->getKey(),
            'date_heure' => now()->subDays(30),
        ]);

        $resultats = app(ChargePortefeuille::class)->pourCommerciaux([$commercial->getKey()]);

        $ligne = $resultats[$commercial->getKey()];
        $this->assertSame(2, $ligne['comptes_actifs']);
        $this->assertSame(1_500_000, $ligne['montant_potentiel_total']);
        $this->assertSame(1, $ligne['comptes_non_travailles']);
        $this->assertSame(0, $ligne['actions_en_retard']);
    }

    /**
     * Une affectation TERMINALE (cloturee_succes) ne compte dans AUCUN des
     * trois indicateurs derives de la partition active (RG-27).
     */
    public function test_les_affectations_terminales_ne_comptent_pas(): void
    {
        $commercial = Utilisateur::factory()->create(['filiale_id' => $this->filiale->getKey()]);
        $tiers = Tiers::factory()->create(['filiale_id' => $this->filiale->getKey()]);

        AffectationCompte::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'tiers_id' => $tiers->getKey(),
            'commercial_id' => $commercial->getKey(),
            'montant_potentiel' => 9_999_999,
            'statut' => 'cloturee_succes',
            'cloture_at' => now(),
        ]);

        $resultats = app(ChargePortefeuille::class)->pourCommerciaux([$commercial->getKey()]);

        $this->assertArrayNotHasKey(
            $commercial->getKey(),
            $resultats,
            'Un commercial sans AUCUNE ligne active ni action est ABSENT du tableau (meme convention que CouvertureDecisionnelle::pourPistes).'
        );
    }

    /**
     * Un compte SANS AUCUNE activite (jamais travaille depuis sa creation)
     * est lui aussi compte 'non travaille'.
     */
    public function test_un_compte_sans_aucune_activite_est_compte_non_travaille(): void
    {
        $commercial = Utilisateur::factory()->create(['filiale_id' => $this->filiale->getKey()]);
        $tiers = Tiers::factory()->create(['filiale_id' => $this->filiale->getKey()]);

        AffectationCompte::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'tiers_id' => $tiers->getKey(),
            'commercial_id' => $commercial->getKey(),
            'statut' => 'affectee',
        ]);

        $resultats = app(ChargePortefeuille::class)->pourCommerciaux([$commercial->getKey()]);

        $this->assertSame(1, $resultats[$commercial->getKey()]['comptes_non_travailles']);
    }

    /**
     * montant_potentiel NULL compte pour 0 dans la somme mais reste compte
     * dans comptes_actifs (docs/api.md ligne 88, schema LigneChargePortefeuille).
     */
    public function test_montant_potentiel_null_compte_pour_zero_dans_la_somme(): void
    {
        $commercial = Utilisateur::factory()->create(['filiale_id' => $this->filiale->getKey()]);
        $tiers = Tiers::factory()->create(['filiale_id' => $this->filiale->getKey()]);

        AffectationCompte::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'tiers_id' => $tiers->getKey(),
            'commercial_id' => $commercial->getKey(),
            'montant_potentiel' => null,
            'statut' => 'affectee',
        ]);

        $resultats = app(ChargePortefeuille::class)->pourCommerciaux([$commercial->getKey()]);

        $this->assertSame(1, $resultats[$commercial->getKey()]['comptes_actifs']);
        $this->assertSame(0, $resultats[$commercial->getKey()]['montant_potentiel_total']);
    }

    /**
     * actions_en_retard : MEME DEFINITION que RG-12 — statut dans
     * { a_faire, en_cours } ET echeance < aujourd'hui. Une action REALISEE a
     * echeance passee n'est JAMAIS en retard : elle est terminee.
     */
    public function test_actions_en_retard_suit_la_definition_du_retard(): void
    {
        $responsable = Utilisateur::factory()->create(['filiale_id' => $this->filiale->getKey()]);

        ActionSuivi::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'responsable_id' => $responsable->getKey(),
            'statut' => 'a_faire',
            'echeance' => now()->subDays(3)->toDateString(),
        ]);
        ActionSuivi::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'responsable_id' => $responsable->getKey(),
            'statut' => 'realisee',
            'echeance' => now()->subDays(10)->toDateString(),
        ]);
        ActionSuivi::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'responsable_id' => $responsable->getKey(),
            'statut' => 'a_faire',
            'echeance' => now()->addWeek()->toDateString(),
        ]);

        $resultats = app(ChargePortefeuille::class)->pourCommerciaux([$responsable->getKey()]);

        $this->assertSame(1, $resultats[$responsable->getKey()]['actions_en_retard']);
    }

    /**
     * Un commercial SANS affectation mais avec une action en retard doit
     * quand meme apparaitre, avec les indicateurs d'affectation A ZERO.
     */
    public function test_un_commercial_sans_affectation_apparait_via_ses_actions_en_retard(): void
    {
        $responsable = Utilisateur::factory()->create(['filiale_id' => $this->filiale->getKey()]);

        ActionSuivi::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'responsable_id' => $responsable->getKey(),
            'statut' => 'en_cours',
            'echeance' => now()->subDay()->toDateString(),
        ]);

        $resultats = app(ChargePortefeuille::class)->pourCommerciaux([$responsable->getKey()]);

        $this->assertSame(0, $resultats[$responsable->getKey()]['comptes_actifs']);
        $this->assertSame(0, $resultats[$responsable->getKey()]['montant_potentiel_total']);
        $this->assertSame(0, $resultats[$responsable->getKey()]['comptes_non_travailles']);
        $this->assertSame(1, $resultats[$responsable->getKey()]['actions_en_retard']);
    }

    /**
     * ARB-L3-03 — le delai est LU DANS LE PARAMETRE DE LA FILIALE, jamais
     * code en dur : une filiale qui le porte a 3 jours voit un compte de 5
     * jours deja NON TRAVAILLE, la ou le defaut (15) l'aurait encore compte
     * comme travaille.
     */
    public function test_le_delai_de_non_travail_est_lu_dans_le_parametre_de_la_filiale(): void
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
                return 3;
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

        $commercial = Utilisateur::factory()->create(['filiale_id' => $this->filiale->getKey()]);
        $tiers = Tiers::factory()->create(['filiale_id' => $this->filiale->getKey()]);

        AffectationCompte::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'tiers_id' => $tiers->getKey(),
            'commercial_id' => $commercial->getKey(),
            'statut' => 'affectee',
        ]);
        Activite::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'tiers_id' => $tiers->getKey(),
            'date_heure' => now()->subDays(5),
        ]);

        $resultats = app(ChargePortefeuille::class)->pourCommerciaux([$commercial->getKey()]);

        $this->assertSame(
            1,
            $resultats[$commercial->getKey()]['comptes_non_travailles'],
            'Avec un delai de filiale a 3 jours, une activite vieille de 5 jours doit rendre le compte NON TRAVAILLE.'
        );
    }

    /**
     * Aucun identifiant demande : aucune requete inutile, tableau vide.
     */
    public function test_aucun_utilisateur_demande_rend_un_tableau_vide(): void
    {
        $this->assertSame([], app(ChargePortefeuille::class)->pourCommerciaux([]));
    }

    // -----------------------------------------------------------------
    // Mission BACKEND-suivi (ecart maquette 42 second tableau « Comptes
    // non travailles », 12/10/2026) — requeteComptesNonTravailles() :
    // LISTE NOMMEE, pas un compteur. MEME SEUIL, MEME SOURCE que
    // pourCommerciaux()['comptes_non_travailles'] ci-dessus.
    // -----------------------------------------------------------------

    public function test_requete_comptes_non_travailles_rend_une_ligne_par_compte_non_travaille(): void
    {
        $commercial = Utilisateur::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'nom' => 'Kone',
            'prenom' => 'Awa',
        ]);

        // Compte TRAVAILLE (activite recente) : absent du jeu.
        $tiersTravaille = Tiers::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'raison_sociale' => 'Travaille SARL',
        ]);
        AffectationCompte::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'tiers_id' => $tiersTravaille->getKey(),
            'commercial_id' => $commercial->getKey(),
            'statut' => 'affectee',
        ]);
        Activite::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'tiers_id' => $tiersTravaille->getKey(),
            'date_heure' => now()->subDays(2),
        ]);

        // Compte NON TRAVAILLE (activite plus vieille que le seuil par
        // defaut, 15 jours) : doit apparaitre avec son tiers et son
        // titulaire.
        $tiersNonTravaille = Tiers::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'raison_sociale' => 'Non Travaille SARL',
        ]);
        $affectationNonTravaillee = AffectationCompte::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'tiers_id' => $tiersNonTravaille->getKey(),
            'commercial_id' => $commercial->getKey(),
            'statut' => 'en_prospection',
        ]);
        $affectationNonTravaillee->forceFill(['created_at' => now()->subDays(40)])->save();
        Activite::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'tiers_id' => $tiersNonTravaille->getKey(),
            'date_heure' => now()->subDays(30),
        ]);

        $lignes = app(ChargePortefeuille::class)
            ->requeteComptesNonTravailles([$commercial->getKey()])
            ->get();

        $this->assertCount(1, $lignes);
        $ligne = $lignes->first();
        $this->assertSame($affectationNonTravaillee->getKey(), (int) $ligne->affectation_id);
        $this->assertSame($tiersNonTravaille->getKey(), (int) $ligne->tiers_id);
        $this->assertSame('Non Travaille SARL', $ligne->tiers_raison_sociale);
        $this->assertSame($commercial->getKey(), (int) $ligne->commercial_id);
        $this->assertSame('Kone', $ligne->commercial_nom);
        $this->assertSame('Awa', $ligne->commercial_prenom);
        $this->assertNotNull(
            $ligne->derniere_activite_le,
            'Une activite ANCIENNE (30 jours, anterieure au seuil de 15 jours) existe deja : elle reste la derniere connue.'
        );
    }

    /**
     * Un compte JAMAIS travaille (aucune core_activite) apparait aussi,
     * MEME COMPORTEMENT que comptes_non_travailles (compteur) ci-dessus.
     */
    public function test_requete_comptes_non_travailles_inclut_un_compte_sans_aucune_activite(): void
    {
        $commercial = Utilisateur::factory()->create(['filiale_id' => $this->filiale->getKey()]);
        $tiers = Tiers::factory()->create(['filiale_id' => $this->filiale->getKey()]);

        AffectationCompte::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'tiers_id' => $tiers->getKey(),
            'commercial_id' => $commercial->getKey(),
            'statut' => 'affectee',
        ]);

        $lignes = app(ChargePortefeuille::class)->requeteComptesNonTravailles([$commercial->getKey()])->get();

        $this->assertCount(1, $lignes);
        $this->assertNull(
            $lignes->first()->derniere_activite_le,
            'Sans aucune core_activite, derniere_activite_le doit rester NULL (le Resource retombe alors sur affecte_depuis_le).'
        );
    }

    /**
     * Une affectation TERMINALE (RG-27) n'entre jamais dans cette liste,
     * MEME COMPORTEMENT que la partition ACTIVE de pourCommerciaux().
     */
    public function test_requete_comptes_non_travailles_exclut_les_affectations_terminales(): void
    {
        $commercial = Utilisateur::factory()->create(['filiale_id' => $this->filiale->getKey()]);
        $tiers = Tiers::factory()->create(['filiale_id' => $this->filiale->getKey()]);

        AffectationCompte::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'tiers_id' => $tiers->getKey(),
            'commercial_id' => $commercial->getKey(),
            'statut' => 'cloturee_succes',
            'cloture_at' => now(),
        ]);

        $this->assertSame(0, app(ChargePortefeuille::class)->requeteComptesNonTravailles([$commercial->getKey()])->count());
    }

    /**
     * Aucun identifiant demande : aucune requete inutile, ensemble vide
     * (meme convention que pourCommerciaux([])).
     */
    public function test_requete_comptes_non_travailles_est_vide_sans_identifiant_demande(): void
    {
        $this->assertSame(0, app(ChargePortefeuille::class)->requeteComptesNonTravailles([])->count());
    }
}
