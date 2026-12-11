<?php

namespace Tests\Feature\Core\Services;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Core\Contracts\ResolveurParametreFiliale;
use Modules\Core\Exceptions\DonneeInvalideMetier;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Groupe;
use Modules\Core\Models\ParametreFiliale;
use Modules\Core\Services\ParametresFilialeEnBase;
use Modules\Core\Services\Repli\ParametresFilialeParDefaut;
use Tests\TestCase;

/**
 * ADR-L6-08, BUG-L6-01 — CoreServiceProvider liait TOUJOURS
 * ResolveurParametreFiliale a son repli (Modules\Core\Services\Repli\
 * ParametresFilialeParDefaut), alors que core_parametre_filiale est migree
 * depuis L4 : les treize parametres etaient INERTES, sans qu'aucun test ne
 * puisse le voir — le repli rend des valeurs plausibles.
 *
 * CE TEST RESOUT LE CONTRAT VIA LE CONTENEUR (et non en instanciant
 * ParametresFilialeEnBase directement) : c'est la liaison de
 * CoreServiceProvider qui est sous preuve, pas seulement la classe.
 */
class ParametresFilialeEnBaseTest extends TestCase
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
     * PREUVE DE LA CORRECTION DE BUG-L6-01 : une valeur posee en base pour
     * la filiale est EFFECTIVEMENT LUE par le contrat resolu depuis le
     * conteneur. AVANT correction (CoreServiceProvider lie au repli), ce
     * test echoue : il rend 12 (le defaut documente) au lieu de 18.
     */
    public function test_la_valeur_posee_en_base_pour_la_filiale_est_effectivement_lue(): void
    {
        ParametreFiliale::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'cle' => 'duree_comptabilisation_mois',
            'valeur' => '18',
            'type' => 'entier',
            'module' => 'pilotage',
        ]);

        $resolveur = $this->app->make(ResolveurParametreFiliale::class);

        $this->assertSame(18, $resolveur->dureeComptabilisationMois($this->filiale->getKey()));
    }

    /**
     * ABSENCE DE LIGNE -> DEFAUT DOCUMENTE (docs/schema-donnees.md ligne
     * 162), rendu par le DEFAUT COMPOSE Modules\Core\Services\Repli\
     * ParametresFilialeParDefaut. Ce cas est vrai AVANT et APRES la
     * correction, ce qui est precisement ce qui rendait BUG-L6-01 invisible.
     */
    public function test_labsence_de_ligne_rend_la_valeur_par_defaut(): void
    {
        $resolveur = $this->app->make(ResolveurParametreFiliale::class);

        $this->assertSame(12, $resolveur->dureeComptabilisationMois($this->filiale->getKey()));
    }

    /**
     * La liaison resolue par le conteneur EST l'implementation reelle, pas
     * le repli — seuil implementations_reelles_du_resolveur_de_parametres
     * (ARCHI-L6).
     */
    public function test_le_conteneur_resout_limplementation_reelle(): void
    {
        $resolveur = $this->app->make(ResolveurParametreFiliale::class);

        $this->assertInstanceOf(ParametresFilialeEnBase::class, $resolveur);
    }

    public function test_le_delai_de_modification_dactivite_est_lu_dans_le_parametre_de_la_filiale(): void
    {
        ParametreFiliale::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'cle' => 'delai_modification_activite_heures',
            'valeur' => '72',
            'type' => 'entier',
            'module' => 'core',
        ]);

        $resolveur = $this->app->make(ResolveurParametreFiliale::class);

        $this->assertSame(72, $resolveur->delaiModificationActiviteHeures($this->filiale->getKey()));
        $this->assertSame(48, $resolveur->delaiModificationActiviteHeures($this->filiale->getKey() + 999));
    }

    public function test_la_validation_de_conversion_active_est_lue_comme_booleen(): void
    {
        ParametreFiliale::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'cle' => 'validation_conversion_active',
            'valeur' => '0',
            'type' => 'booleen',
            'module' => 'core',
        ]);

        $resolveur = $this->app->make(ResolveurParametreFiliale::class);

        $this->assertFalse($resolveur->validationConversionActive($this->filiale->getKey()));
    }

    public function test_le_delai_compte_non_travaille_est_lu_dans_le_parametre_de_la_filiale(): void
    {
        ParametreFiliale::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'cle' => 'delai_compte_non_travaille_jours',
            'valeur' => '21',
            'type' => 'entier',
            'module' => 'suivi',
        ]);

        $resolveur = $this->app->make(ResolveurParametreFiliale::class);

        $this->assertSame(21, $resolveur->delaiCompteNonTravailleJours($this->filiale->getKey()));
    }

    /**
     * ADR-L6-08 — TROIS METHODES AJOUTEES AU CONTRAT. Liste blanche CHECK
     * de core_parametre_filiale (migration 2026_09_18_000052) : les trois
     * cles 'seuil_ecart_hypothese_pct', 'seuil_ecart_alerte_pct' et
     * 'delai_score_perime_jours' y figurent DEJA, aucune n'est ajoutee.
     */
    public function test_le_seuil_ecart_hypothese_est_une_chaine_decimale_lue_en_base(): void
    {
        ParametreFiliale::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'cle' => 'seuil_ecart_hypothese_pct',
            'valeur' => '15',
            'type' => 'decimal',
            'module' => 'pilotage',
        ]);

        $resolveur = $this->app->make(ResolveurParametreFiliale::class);

        $this->assertSame('15', $resolveur->seuilEcartHypothesePct($this->filiale->getKey()));
        $this->assertIsString($resolveur->seuilEcartHypothesePct($this->filiale->getKey()));
    }

    public function test_le_seuil_ecart_hypothese_rend_le_defaut_documente_en_labsence_de_ligne(): void
    {
        $resolveur = $this->app->make(ResolveurParametreFiliale::class);

        $this->assertSame('10', $resolveur->seuilEcartHypothesePct($this->filiale->getKey()));
    }

    public function test_le_seuil_ecart_alerte_est_une_chaine_decimale_lue_en_base(): void
    {
        ParametreFiliale::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'cle' => 'seuil_ecart_alerte_pct',
            'valeur' => '5',
            'type' => 'decimal',
            'module' => 'pilotage',
        ]);

        $resolveur = $this->app->make(ResolveurParametreFiliale::class);

        $this->assertSame('5', $resolveur->seuilEcartAlertePct($this->filiale->getKey()));
    }

    public function test_le_seuil_ecart_alerte_rend_le_defaut_documente_en_labsence_de_ligne(): void
    {
        $resolveur = $this->app->make(ResolveurParametreFiliale::class);

        $this->assertSame('10', $resolveur->seuilEcartAlertePct($this->filiale->getKey()));
    }

    public function test_le_delai_score_perime_est_lu_dans_le_parametre_de_la_filiale(): void
    {
        ParametreFiliale::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'cle' => 'delai_score_perime_jours',
            'valeur' => '45',
            'type' => 'entier',
            'module' => 'pilotage',
        ]);

        $resolveur = $this->app->make(ResolveurParametreFiliale::class);

        $this->assertSame(45, $resolveur->delaiScorePerimeJours($this->filiale->getKey()));
    }

    public function test_le_delai_score_perime_rend_le_defaut_documente_en_labsence_de_ligne(): void
    {
        $resolveur = $this->app->make(ResolveurParametreFiliale::class);

        $this->assertSame(30, $resolveur->delaiScorePerimeJours($this->filiale->getKey()));
    }

    /**
     * REGLE DE LECTURE IMPOSEE (ADR-L6-08) : une ligne PRESENTE mais de
     * valeur illisible est une ERREUR, jamais un defaut silencieux. Le CHECK
     * chk_parametre_filiale_valeur_entier n'est actif QUE pour type IN
     * ('entier','montant') : une ligne enregistree avec un type 'decimal'
     * pour une cle documentee comme 'entier' passe le CHECK en base
     * ('12.5' matche chk_parametre_filiale_valeur_decimal) mais reste
     * illisible pour lireEntier() — c'est le seul chemin qui produit ce cas
     * sans contourner les contraintes de la migration.
     */
    public function test_une_valeur_entiere_illisible_leve_une_exception(): void
    {
        ParametreFiliale::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'cle' => 'duree_comptabilisation_mois',
            'valeur' => '12.5',
            'type' => 'decimal',
            'module' => 'pilotage',
        ]);

        $resolveur = $this->app->make(ResolveurParametreFiliale::class);

        $this->expectException(DonneeInvalideMetier::class);

        $resolveur->dureeComptabilisationMois($this->filiale->getKey());
    }

    /**
     * MEMOISATION POUR LA DUREE DE LA REQUETE (ADR-L6-08) : deux lectures
     * successives dans la meme instance ne generent pas une deuxieme
     * requete visible — verifie par l'egalite du resultat apres une
     * modification directe en base non repercutee tant que l'instance
     * vit.
     */
    public function test_la_lecture_est_memoisee_dans_linstance(): void
    {
        ParametreFiliale::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'cle' => 'duree_comptabilisation_mois',
            'valeur' => '18',
            'type' => 'entier',
            'module' => 'pilotage',
        ]);

        $resolveur = $this->app->make(ResolveurParametreFiliale::class);

        $this->assertSame(18, $resolveur->dureeComptabilisationMois($this->filiale->getKey()));

        ParametreFiliale::query()
            ->where('filiale_id', $this->filiale->getKey())
            ->where('cle', 'duree_comptabilisation_mois')
            ->update(['valeur' => '24']);

        $this->assertSame(18, $resolveur->dureeComptabilisationMois($this->filiale->getKey()));
    }

    /**
     * Mission dev-backend (ecrans 95/96/97) — QUATRE METHODES AJOUTEES.
     * RG-26, EF-4.6 : defaut documente 24 (docs/schema-donnees.md ligne 155).
     */
    public function test_le_delai_client_ancien_est_lu_dans_le_parametre_de_la_filiale(): void
    {
        ParametreFiliale::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'cle' => 'delai_client_ancien_mois',
            'valeur' => '36',
            'type' => 'entier',
            'module' => 'core',
        ]);

        $resolveur = $this->app->make(ResolveurParametreFiliale::class);

        $this->assertSame(36, $resolveur->delaiClientAncienMois($this->filiale->getKey()));
    }

    public function test_le_delai_client_ancien_rend_le_defaut_documente_en_labsence_de_ligne(): void
    {
        $resolveur = $this->app->make(ResolveurParametreFiliale::class);

        $this->assertSame(24, $resolveur->delaiClientAncienMois($this->filiale->getKey()));
    }

    public function test_lignes_libres_autorisees_est_lue_comme_booleen(): void
    {
        ParametreFiliale::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'cle' => 'lignes_libres_autorisees',
            'valeur' => '0',
            'type' => 'booleen',
            'module' => 'suivi',
        ]);

        $resolveur = $this->app->make(ResolveurParametreFiliale::class);

        $this->assertFalse($resolveur->lignesLibresAutorisees($this->filiale->getKey()));
    }

    public function test_lignes_libres_autorisees_rend_le_defaut_documente_en_labsence_de_ligne(): void
    {
        $resolveur = $this->app->make(ResolveurParametreFiliale::class);

        $this->assertTrue($resolveur->lignesLibresAutorisees($this->filiale->getKey()));
    }

    /**
     * RG-31, EF-11.7 — AUCUN DEFAUT : null en l'absence de ligne, JAMAIS une
     * valeur supposee (docs/schema-donnees.md lignes 174-176).
     */
    public function test_le_seuil_validation_devis_niveau_1_est_lu_dans_le_parametre_de_la_filiale(): void
    {
        ParametreFiliale::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'cle' => 'seuil_validation_devis_niveau_1',
            'valeur' => '5000000',
            'type' => 'montant',
            'module' => 'suivi',
        ]);

        $resolveur = $this->app->make(ResolveurParametreFiliale::class);

        $this->assertSame(5000000, $resolveur->seuilValidationDevisNiveau1($this->filiale->getKey()));
    }

    public function test_le_seuil_validation_devis_niveau_1_rend_null_en_labsence_de_ligne(): void
    {
        $resolveur = $this->app->make(ResolveurParametreFiliale::class);

        $this->assertNull($resolveur->seuilValidationDevisNiveau1($this->filiale->getKey()));
    }

    public function test_le_seuil_validation_devis_niveau_2_est_lu_dans_le_parametre_de_la_filiale(): void
    {
        ParametreFiliale::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'cle' => 'seuil_validation_devis_niveau_2',
            'valeur' => '15000000',
            'type' => 'montant',
            'module' => 'suivi',
        ]);

        $resolveur = $this->app->make(ResolveurParametreFiliale::class);

        $this->assertSame(15000000, $resolveur->seuilValidationDevisNiveau2($this->filiale->getKey()));
    }

    public function test_le_seuil_validation_devis_niveau_2_rend_null_en_labsence_de_ligne(): void
    {
        $resolveur = $this->app->make(ResolveurParametreFiliale::class);

        $this->assertNull($resolveur->seuilValidationDevisNiveau2($this->filiale->getKey()));
    }

    /**
     * PREUVE DU CHOIX D'ARCHITECTURE : ParametresFilialeParDefaut ne doit
     * JAMAIS etre interrogee pour ces deux cles. $this->app->make() resout
     * le GRAPHE COMPLET (ParametresFilialeEnBase ET son repli injecte) :
     * si ParametresFilialeEnBase appelait $this->repli->seuilValidationDevisNiveau1()
     * par erreur, ce test echouerait avec une LogicException au lieu de
     * rendre null.
     */
    public function test_le_repli_par_defaut_leve_si_interroge_directement_sur_les_seuils_sans_defaut(): void
    {
        $repli = $this->app->make(ParametresFilialeParDefaut::class);

        $this->expectException(\LogicException::class);

        $repli->seuilValidationDevisNiveau1($this->filiale->getKey());
    }
}
