<?php

namespace Tests\Unit\Pilotage;

use Modules\Core\Exceptions\DonneeInvalideMetier;
use Modules\Pilotage\Services\CalculCascade;
use Tests\TestCase;

/**
 * RG-P18, ADR-L6-01 — docs/tests.md § 1, docs/calculs.md § 4. FONCTION PURE :
 * aucune base, aucun etat. Les CINQ lignes de reference (quatre lignes
 * d'offre + le total) et l'ecart d'arrondi '0.0875' sont un CONTRAT :
 * comparaison en ENTIERS STRICTS et en CHAINES, jamais de tolerance. Si le
 * code diverge, c'est le code qui a tort (ARCHI-L6 seuils_qualite.
 * lignes_de_reference_cascade_reproduites).
 */
class CalculCascadeTest extends TestCase
{
    private CalculCascade $service;

    protected function setUp(): void
    {
        parent::setUp();

        $this->service = new CalculCascade;
    }

    /**
     * Jeu de reference docs/tests.md § 1 : objectif 400 000 000, closing
     * 0,25, rdv 3, piste->offre 0,50. Etudes 35 %/25 M, Conseil 10 %/15 M,
     * Formation 20 %/10 M, Facilitation 35 %/40 M.
     */
    public function test_reproduit_les_cinq_lignes_de_reference_de_la_cascade(): void
    {
        $resultat = $this->service->calculer(
            objectifCa: 400_000_000,
            tauxClosingDecimal: '0.2500',
            tauxPisteOffreDecimal: '0.5000',
            rdvMoyensParOffreDecimal: '3.0',
            lignes: [
                ['ligne_offre_id' => 1, 'part' => '0.3500', 'ticket_moyen' => 25_000_000],
                ['ligne_offre_id' => 2, 'part' => '0.1000', 'ticket_moyen' => 15_000_000],
                ['ligne_offre_id' => 3, 'part' => '0.2000', 'ticket_moyen' => 10_000_000],
                ['ligne_offre_id' => 4, 'part' => '0.3500', 'ticket_moyen' => 40_000_000],
            ],
        );

        $attendu = [
            1 => ['affaires' => 6, 'offres' => 24, 'pipeline_requis' => 600_000_000, 'rdv_requis' => 72, 'pistes_requises' => 48],
            2 => ['affaires' => 3, 'offres' => 12, 'pipeline_requis' => 180_000_000, 'rdv_requis' => 36, 'pistes_requises' => 24],
            3 => ['affaires' => 8, 'offres' => 32, 'pipeline_requis' => 320_000_000, 'rdv_requis' => 96, 'pistes_requises' => 64],
            4 => ['affaires' => 4, 'offres' => 16, 'pipeline_requis' => 640_000_000, 'rdv_requis' => 48, 'pistes_requises' => 32],
        ];

        foreach ($resultat['lignes'] as $ligne) {
            $ref = $attendu[$ligne['ligne_offre_id']];
            $this->assertSame($ref['affaires'], $ligne['affaires'], 'affaires ligne '.$ligne['ligne_offre_id']);
            $this->assertSame($ref['offres'], $ligne['offres'], 'offres ligne '.$ligne['ligne_offre_id']);
            $this->assertSame($ref['pipeline_requis'], $ligne['pipeline_requis'], 'pipeline ligne '.$ligne['ligne_offre_id']);
            $this->assertSame($ref['rdv_requis'], $ligne['rdv_requis'], 'rdv ligne '.$ligne['ligne_offre_id']);
            $this->assertSame($ref['pistes_requises'], $ligne['pistes_requises'], 'pistes ligne '.$ligne['ligne_offre_id']);
        }

        $this->assertSame(21, $resultat['total']['affaires']);
        $this->assertSame(84, $resultat['total']['offres']);
        $this->assertSame(1_740_000_000, $resultat['total']['pipeline_requis']);
        $this->assertSame(252, $resultat['total']['rdv_requis']);
        $this->assertSame(168, $resultat['total']['pistes_requises']);

        // Le total est la SOMME DES LIGNES, jamais un calcul direct sur
        // l'objectif (docs/calculs.md ligne 94) : totaliser d'abord et
        // arrondir ensuite donnerait 20 affaires la ou la reference exige 21.
        $sommeAffaires = array_sum(array_column($resultat['lignes'], 'affaires'));
        $this->assertSame($sommeAffaires, $resultat['total']['affaires']);

        // Ecart d'arrondi : Somme(affaires x ticket) = 435 000 000 pour un
        // objectif de 400 000 000, ratio '0.0875'.
        $this->assertSame(35_000_000, $resultat['ecart']['fcfa']);
        $this->assertSame('0.0875', $resultat['ecart']['ratio']);
    }

    public function test_le_total_direct_sur_lobjectif_rendrait_vingt_affaires_au_lieu_de_vingt_et_un(): void
    {
        // Piege exact de docs/calculs.md ligne 94 : ceilDiv(objectif_ca,
        // ticket_moyen_moyen) sur l'objectif GLOBAL ne vaut PAS la somme des
        // arrondis par ligne. On le prouve en calculant directement sur
        // l'objectif total avec un ticket moyen pondere fictif — 21 (la
        // somme des lignes) diverge de 20 (le calcul direct naif).
        $resultat = $this->service->calculer(
            objectifCa: 400_000_000,
            tauxClosingDecimal: '0.2500',
            tauxPisteOffreDecimal: '0.5000',
            rdvMoyensParOffreDecimal: '3.0',
            lignes: [
                ['ligne_offre_id' => 1, 'part' => '0.3500', 'ticket_moyen' => 25_000_000],
                ['ligne_offre_id' => 2, 'part' => '0.1000', 'ticket_moyen' => 15_000_000],
                ['ligne_offre_id' => 3, 'part' => '0.2000', 'ticket_moyen' => 10_000_000],
                ['ligne_offre_id' => 4, 'part' => '0.3500', 'ticket_moyen' => 40_000_000],
            ],
        );

        $calculDirectSurLObjectif = CalculCascade::ceilDiv(400_000_000, 20_000_000);

        $this->assertSame(20, $calculDirectSurLObjectif);
        $this->assertNotSame($calculDirectSurLObjectif, $resultat['total']['affaires']);
        $this->assertSame(21, $resultat['total']['affaires']);
    }

    public function test_un_taux_de_closing_a_0_9999_reste_exact(): void
    {
        $resultat = $this->service->calculer(
            objectifCa: 100_000_000,
            tauxClosingDecimal: '0.9999',
            tauxPisteOffreDecimal: '0.5000',
            rdvMoyensParOffreDecimal: '3.0',
            lignes: [
                ['ligne_offre_id' => 1, 'part' => '1.0000', 'ticket_moyen' => 10_000_000],
            ],
        );

        $ligne = $resultat['lignes'][0];
        // affaires = ceilDiv(100 000 000, 10 000 000) = 10
        $this->assertSame(10, $ligne['affaires']);
        // offres = ceilDiv(10 x 10000, 9999) = ceilDiv(100000, 9999) = 11
        $this->assertSame(11, $ligne['offres']);
    }

    public function test_une_part_unique_a_1_0000_couvre_tout_lobjectif(): void
    {
        $resultat = $this->service->calculer(
            objectifCa: 400_000_000,
            tauxClosingDecimal: '0.2500',
            tauxPisteOffreDecimal: '0.5000',
            rdvMoyensParOffreDecimal: '3.0',
            lignes: [
                ['ligne_offre_id' => 1, 'part' => '1.0000', 'ticket_moyen' => 25_000_000],
            ],
        );

        $this->assertSame(400_000_000, $resultat['lignes'][0]['objectif_ligne']);
    }

    public function test_un_ticket_moyen_superieur_a_lobjectif_de_ligne_rend_une_affaire_pas_zero(): void
    {
        $resultat = $this->service->calculer(
            objectifCa: 400_000_000,
            tauxClosingDecimal: '0.2500',
            tauxPisteOffreDecimal: '0.5000',
            rdvMoyensParOffreDecimal: '3.0',
            lignes: [
                ['ligne_offre_id' => 1, 'part' => '0.0100', 'ticket_moyen' => 900_000_000],
            ],
        );

        $this->assertSame(1, $resultat['lignes'][0]['affaires']);
    }

    public function test_ceildiv_arrondit_au_superieur_strict(): void
    {
        $this->assertSame(6, CalculCascade::ceilDiv(140_000_000, 25_000_000));
        $this->assertSame(1, CalculCascade::ceilDiv(1, 1_000_000));
        $this->assertSame(5, CalculCascade::ceilDiv(100, 20));
    }

    public function test_demisup_arrondit_au_demi_superieur(): void
    {
        $this->assertSame(140_000_000, CalculCascade::demiSup(400_000_000 * 3500, 10_000));
        $this->assertSame(0, CalculCascade::demiSup(0, 10_000));
    }

    public function test_endixmilliemes_et_endixiemes_sont_symetriques(): void
    {
        $this->assertSame(2500, CalculCascade::enDixMilliemes('0.2500'));
        $this->assertSame(0, CalculCascade::enDixMilliemes('0.0000'));
        $this->assertSame(30, CalculCascade::enDixiemes('3.0'));
        $this->assertSame(45, CalculCascade::enDixiemes('4.5'));
    }

    public function test_endixmilliemes_refuse_un_format_invalide(): void
    {
        $this->expectException(DonneeInvalideMetier::class);

        CalculCascade::enDixMilliemes('0.25');
    }

    public function test_endixiemes_refuse_un_format_invalide(): void
    {
        $this->expectException(DonneeInvalideMetier::class);

        CalculCascade::enDixiemes('3.00');
    }

    /**
     * standards.taux_parts_et_poids.conversion_des_pourcentages_de_parametre —
     * PIEGE NOMME : '10' signifie DIX POUR CENT, pct_e4 = valeur x 100,
     * JAMAIS valeur x 10000. Teste sur '10', '0.5' et '100'.
     */
    public function test_convertirpourcentageendixmilliemes_applique_la_conversion_imposee(): void
    {
        $this->assertSame(1000, CalculCascade::convertirPourcentageEnDixMilliemes('10'));
        $this->assertSame(50, CalculCascade::convertirPourcentageEnDixMilliemes('0.5'));
        $this->assertSame(10000, CalculCascade::convertirPourcentageEnDixMilliemes('100'));
    }

    public function test_convertirpourcentageendixmilliemes_refuse_un_format_invalide(): void
    {
        $this->expectException(DonneeInvalideMetier::class);

        CalculCascade::convertirPourcentageEnDixMilliemes('10.555');
    }

    public function test_une_liste_de_lignes_vide_avec_un_objectif_nul_rend_des_totaux_nuls(): void
    {
        $resultat = $this->service->calculer(
            objectifCa: 0,
            tauxClosingDecimal: '0.2500',
            tauxPisteOffreDecimal: '0.5000',
            rdvMoyensParOffreDecimal: '3.0',
            lignes: [],
        );

        $this->assertSame([], $resultat['lignes']);
        $this->assertSame(0, $resultat['total']['affaires']);
        $this->assertSame(0, $resultat['ecart']['fcfa']);
        $this->assertSame('0.0000', $resultat['ecart']['ratio']);
    }
}
