<?php

namespace Tests\Feature\Core\Services;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Core\Contracts\ResolveurParametreFiliale;
use Modules\Core\Exceptions\ConflitDonnees;
use Modules\Core\Exceptions\DonneeInvalideMetier;
use Modules\Core\Models\Contact;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Groupe;
use Modules\Core\Models\HistoriqueStatutTiers;
use Modules\Core\Models\Tiers;
use Modules\Core\Models\Utilisateur;
use Modules\Core\Services\ConversionTiers;
use Modules\Core\Services\TransitionStatutTiers;
use Tests\TestCase;

/**
 * ARCHI-L2 § ADR-L2-04 — RG-25, EF-4.2, EF-4.3. CA-36, CA-37.
 */
class ConversionTiersTest extends TestCase
{
    use RefreshDatabase;

    private Filiale $filiale;

    private Utilisateur $auteur;

    protected function setUp(): void
    {
        parent::setUp();

        $groupe = Groupe::factory()->create();
        $this->filiale = Filiale::factory()->for($groupe)->create();
        $this->auteur = Utilisateur::factory()->create(['filiale_id' => $this->filiale->getKey()]);
    }

    /**
     * @return array{rccm: string, compte_contribuable: string, adresse_facturation: string, contact_facturation_id: int, conditions_paiement: string}
     */
    private function donneesFacturation(Tiers $tiers): array
    {
        $contact = Contact::factory()->create(['filiale_id' => $tiers->filiale_id, 'tiers_id' => $tiers->getKey()]);

        return [
            'rccm' => 'CI-ABJ-2020-B-99999',
            'compte_contribuable' => '1234567A',
            'adresse_facturation' => 'Cocody, Abidjan',
            'contact_facturation_id' => $contact->getKey(),
            'conditions_paiement' => '30 jours net',
        ];
    }

    /**
     * CA-36 — validation_conversion_active=true (defaut, repli documente) :
     * la demande reste EN ATTENTE, tracee par une ligne a valide_par NULL,
     * tiers.statut INCHANGE, aucun code client attribue.
     */
    public function test_demande_avec_validation_active_reste_en_attente(): void
    {
        $tiers = Tiers::factory()->create(['filiale_id' => $this->filiale->getKey()]);
        $donnees = $this->donneesFacturation($tiers);

        $demande = app(ConversionTiers::class)->demander($tiers, $donnees, $this->auteur);

        $this->assertNull($demande->valide_par);
        $tiers->refresh();
        $this->assertSame('prospect', $tiers->statut);
        $this->assertNull($tiers->converti_at);
        $this->assertNull($tiers->code_client);
    }

    public function test_demande_sans_validation_active_convertit_immediatement(): void
    {
        $this->app->bind(ResolveurParametreFiliale::class, fn () => new class implements ResolveurParametreFiliale
        {
            public function delaiModificationActiviteHeures(int $filialeId): int
            {
                return 48;
            }

            public function validationConversionActive(int $filialeId): bool
            {
                return false;
            }

            public function delaiCompteNonTravailleJours(int $filialeId): int
            {
                return 15;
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

        $tiers = Tiers::factory()->create(['filiale_id' => $this->filiale->getKey()]);
        $donnees = $this->donneesFacturation($tiers);

        $demande = app(ConversionTiers::class)->demander($tiers, $donnees, $this->auteur);

        $this->assertSame($this->auteur->getKey(), $demande->valide_par);
        $tiers->refresh();
        $this->assertSame('client', $tiers->statut);
        $this->assertNotNull($tiers->converti_at);
    }

    /**
     * CA-37 — IRREVERSIBLE : client -> prospect refuse en 409.
     */
    public function test_conversion_est_irreversible(): void
    {
        $tiers = Tiers::factory()->client()->create(['filiale_id' => $this->filiale->getKey()]);

        $this->expectException(ConflitDonnees::class);

        app(TransitionStatutTiers::class)->verifier('client', 'prospect');
    }

    public function test_ancien_client_vers_prospect_est_egalement_refuse(): void
    {
        $service = app(TransitionStatutTiers::class);

        $this->assertFalse($service->estAutorisee('ancien_client', 'prospect'));
        $this->assertFalse($service->estAutorisee('client', 'prospect'));
        $this->assertTrue($service->estAutorisee('ancien_client', 'client'));
    }

    /**
     * RG-22, ADR-L2-06 — archiver() ecrit l'entite ET sa ligne d'historique
     * dans la MEME transaction, aucun evenement n'est publie.
     */
    public function test_archiver_bascule_le_statut_et_ecrit_lhistorique(): void
    {
        $tiers = Tiers::factory()->create(['filiale_id' => $this->filiale->getKey(), 'statut' => 'prospect']);

        app(TransitionStatutTiers::class)->archiver($tiers, 'Doublon confirme', $this->auteur);

        $tiers->refresh();
        $this->assertSame('archive', $tiers->statut);

        $historique = HistoriqueStatutTiers::query()->where('tiers_id', $tiers->getKey())->where('nouveau_statut', 'archive')->first();
        $this->assertNotNull($historique);
        $this->assertSame('prospect', $historique->ancien_statut);
        $this->assertSame('Doublon confirme', $historique->motif);
        $this->assertSame($this->auteur->getKey(), $historique->valide_par);
    }

    public function test_archiver_un_tiers_deja_archive_est_refuse(): void
    {
        $tiers = Tiers::factory()->archive()->create(['filiale_id' => $this->filiale->getKey()]);

        try {
            app(TransitionStatutTiers::class)->archiver($tiers, 'Nouvelle tentative', $this->auteur);
            $this->fail('ConflitDonnees attendue.');
        } catch (ConflitDonnees $exception) {
            $this->assertSame('transition_statut_interdite', $exception->codeMetier);
        }
    }

    public function test_valider_sans_demande_echoue(): void
    {
        $tiers = Tiers::factory()->create(['filiale_id' => $this->filiale->getKey()]);

        try {
            app(ConversionTiers::class)->valider($tiers, $this->auteur);
            $this->fail('ConflitDonnees attendue.');
        } catch (ConflitDonnees $exception) {
            $this->assertSame('conversion_sans_demande', $exception->codeMetier);
        }
    }

    public function test_valider_deux_fois_echoue(): void
    {
        $tiers = Tiers::factory()->create(['filiale_id' => $this->filiale->getKey()]);
        $donnees = $this->donneesFacturation($tiers);

        $service = app(ConversionTiers::class);
        $service->demander($tiers, $donnees, $this->auteur);
        $service->valider($tiers, $this->auteur);

        try {
            $service->valider($tiers, $this->auteur);
            $this->fail('ConflitDonnees attendue.');
        } catch (ConflitDonnees $exception) {
            $this->assertSame('conversion_deja_validee', $exception->codeMetier);
        }
    }

    public function test_valider_bascule_le_statut_et_renseigne_converti_at(): void
    {
        $tiers = Tiers::factory()->create(['filiale_id' => $this->filiale->getKey()]);
        $donnees = $this->donneesFacturation($tiers);

        $service = app(ConversionTiers::class);
        $service->demander($tiers, $donnees, $this->auteur);
        $service->valider($tiers, $this->auteur);

        $tiers->refresh();
        $this->assertSame('client', $tiers->statut);
        $this->assertNotNull($tiers->converti_at);
    }

    /**
     * ADR-L2-04 point (2) — fenetre TOCTOU : contact d'un AUTRE tiers.
     */
    public function test_contact_de_facturation_dun_autre_tiers_est_rejete(): void
    {
        $tiers = Tiers::factory()->create(['filiale_id' => $this->filiale->getKey()]);
        $autreTiers = Tiers::factory()->create(['filiale_id' => $this->filiale->getKey()]);
        $contactHorsTiers = Contact::factory()->create(['filiale_id' => $this->filiale->getKey(), 'tiers_id' => $autreTiers->getKey()]);

        $donnees = [
            'rccm' => 'CI-ABJ-2020-B-99999',
            'compte_contribuable' => '1234567A',
            'adresse_facturation' => 'Cocody, Abidjan',
            'contact_facturation_id' => $contactHorsTiers->getKey(),
            'conditions_paiement' => '30 jours net',
        ];

        try {
            app(ConversionTiers::class)->demander($tiers, $donnees, $this->auteur);
            $this->fail('DonneeInvalideMetier attendue.');
        } catch (DonneeInvalideMetier $exception) {
            $this->assertSame('contact_hors_tiers', $exception->codeMetier);
        }
    }

    /**
     * Cas limite SPEC-L2 — deux demandes de conversion simultanees sur le
     * meme tiers : la seconde est refusee, pas de doublon de demande.
     */
    public function test_deux_demandes_simultanees_sur_le_meme_tiers_refusent_la_seconde(): void
    {
        $tiers = Tiers::factory()->create(['filiale_id' => $this->filiale->getKey()]);
        $donnees = $this->donneesFacturation($tiers);

        $service = app(ConversionTiers::class);
        $service->demander($tiers, $donnees, $this->auteur);

        $this->expectException(ConflitDonnees::class);
        $service->demander($tiers, $donnees, $this->auteur);
    }

    public function test_scope_valides_ignore_les_demandes_en_attente(): void
    {
        $tiers = Tiers::factory()->create(['filiale_id' => $this->filiale->getKey()]);
        $donnees = $this->donneesFacturation($tiers);

        app(ConversionTiers::class)->demander($tiers, $donnees, $this->auteur);

        $this->assertSame(0, HistoriqueStatutTiers::query()->valides()->count());

        app(ConversionTiers::class)->valider($tiers, $this->auteur);

        $this->assertSame(1, HistoriqueStatutTiers::query()->valides()->count());
    }
}
