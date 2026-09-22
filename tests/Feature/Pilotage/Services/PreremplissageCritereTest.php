<?php

namespace Tests\Feature\Pilotage\Services;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Core\Contracts\FournisseurCouvertureDecisionnelle;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Groupe;
use Modules\Core\Models\Utilisateur;
use Modules\Core\Services\Repli\CouvertureIndisponible;
use Modules\Pilotage\Models\CritereScoring;
use Modules\Pilotage\Models\GrilleScoring;
use Modules\Pilotage\Models\OptionCritere;
use Modules\Pilotage\Services\PreremplissageCritere;
use Tests\TestCase;

/**
 * RG-P06, EF-P4.7, ADR-L5-06 — PREUVE EXIGEE : la couverture INDISPONIBLE
 * est rendue { source: 'indisponible', valeur_proposee: null }, JAMAIS
 * confondue avec une couverture MESUREE a zero ({ source: 'couverture',
 * valeur_proposee: <option Aucun> }). Les deux cas DOIVENT produire des
 * reponses DIFFERENTES (conventions.strategie_tests.test_du_null_de_couverture).
 */
class PreremplissageCritereTest extends TestCase
{
    use RefreshDatabase;

    private Filiale $filiale;

    private GrilleScoring $grille;

    private CritereScoring $critere;

    /** @var list<OptionCritere> */
    private array $options;

    protected function setUp(): void
    {
        parent::setUp();

        $groupe = Groupe::factory()->create();
        $this->filiale = Filiale::factory()->for($groupe)->create();
        $auteur = Utilisateur::factory()->create(['filiale_id' => $this->filiale->getKey()]);

        $this->grille = GrilleScoring::query()->create([
            'filiale_id' => $this->filiale->getKey(),
            'auteur_id' => $auteur->getKey(),
            'version' => 1,
            'score_min' => 0,
            'statut' => 'brouillon',
        ]);

        $this->critere = CritereScoring::query()->create([
            'filiale_id' => $this->filiale->getKey(),
            'grille_id' => $this->grille->getKey(),
            'libelle' => 'Acces au spectre de decision',
            'ordre' => 1,
            'source_preremplissage' => 'couverture_decisionnelle',
        ]);

        $this->options = [
            OptionCritere::query()->create(['filiale_id' => $this->filiale->getKey(), 'critere_id' => $this->critere->getKey(), 'libelle' => 'Aucun', 'points' => 0, 'ordre' => 1]),
            OptionCritere::query()->create(['filiale_id' => $this->filiale->getKey(), 'critere_id' => $this->critere->getKey(), 'libelle' => 'Partiel', 'points' => 10, 'ordre' => 2]),
            OptionCritere::query()->create(['filiale_id' => $this->filiale->getKey(), 'critere_id' => $this->critere->getKey(), 'libelle' => 'Direct', 'points' => 20, 'ordre' => 3]),
            OptionCritere::query()->create(['filiale_id' => $this->filiale->getKey(), 'critere_id' => $this->critere->getKey(), 'libelle' => 'Engage', 'points' => 30, 'ordre' => 4]),
        ];
    }

    private function fournisseur(?string $couverture): FournisseurCouvertureDecisionnelle
    {
        return new class($couverture) implements FournisseurCouvertureDecisionnelle
        {
            public function __construct(private readonly ?string $couverture) {}

            public function pourPiste(int $pisteId): ?string
            {
                return $this->couverture;
            }
        };
    }

    /**
     * PREUVE EXIGEE — repli reel du projet (Pilocom vendu seul, ou module
     * suivi inactif pour la filiale) : le contrat rend null. AUCUNE option
     * n'est preselectionnee, en particulier PAS l'option « Aucun ».
     */
    public function test_couverture_indisponible_ne_propose_aucune_option_et_ne_devient_jamais_zero(): void
    {
        $service = new PreremplissageCritere(new CouvertureIndisponible);

        $resultat = $service->pourCritere($this->critere, pisteId: 1);

        $this->assertSame('indisponible', $resultat['source']);
        $this->assertNull($resultat['couverture']);
        $this->assertNull($resultat['valeur_proposee'], 'null ne doit JAMAIS devenir l\'option « Aucun » ni aucune autre option.');
    }

    /**
     * PREUVE EXIGEE — une couverture REELLEMENT mesuree a zero (spectre
     * existant, poids non nuls, aucun decideur rencontre) EST une mesure :
     * source = 'couverture', et l'option « Aucun » (palier 1) EST proposee.
     * Ce test et le precedent DOIVENT produire des reponses DIFFERENTES :
     * c'est la seule preuve que null n'a pas ete confondu avec zero.
     */
    public function test_couverture_mesuree_a_zero_propose_reellement_loption_aucun(): void
    {
        $service = new PreremplissageCritere($this->fournisseur('0.0000'));

        $resultat = $service->pourCritere($this->critere, pisteId: 1);

        $this->assertSame('couverture', $resultat['source']);
        $this->assertSame('0.0000', $resultat['couverture']);
        $this->assertSame($this->options[0]->getKey(), $resultat['valeur_proposee'], 'couverture = 0,0000 -> palier 1 « Aucun », REELLEMENT propose.');
    }

    public function test_couverture_partielle_propose_le_palier_2(): void
    {
        $service = new PreremplissageCritere($this->fournisseur('0.3000'));

        $resultat = $service->pourCritere($this->critere, pisteId: 1);

        $this->assertSame($this->options[1]->getKey(), $resultat['valeur_proposee']);
    }

    public function test_couverture_directe_propose_le_palier_3(): void
    {
        $service = new PreremplissageCritere($this->fournisseur('0.6000'));

        $resultat = $service->pourCritere($this->critere, pisteId: 1);

        $this->assertSame($this->options[2]->getKey(), $resultat['valeur_proposee']);
    }

    /**
     * ADR-L5-06 — un critere qui ne porte pas EXACTEMENT quatre options :
     * AUCUNE proposition, meme quand la couverture est connue (source reste
     * 'couverture' : la valeur EST connue, elle n'est simplement pas
     * exploitable pour CE critere).
     */
    public function test_un_critere_a_trois_options_ne_propose_rien(): void
    {
        $critereMalConfigure = CritereScoring::query()->create([
            'filiale_id' => $this->filiale->getKey(),
            'grille_id' => $this->grille->getKey(),
            'libelle' => 'Mal configure',
            'ordre' => 2,
            'source_preremplissage' => 'couverture_decisionnelle',
        ]);
        OptionCritere::query()->create(['filiale_id' => $this->filiale->getKey(), 'critere_id' => $critereMalConfigure->getKey(), 'libelle' => 'A', 'points' => 0, 'ordre' => 1]);
        OptionCritere::query()->create(['filiale_id' => $this->filiale->getKey(), 'critere_id' => $critereMalConfigure->getKey(), 'libelle' => 'B', 'points' => 50, 'ordre' => 2]);
        OptionCritere::query()->create(['filiale_id' => $this->filiale->getKey(), 'critere_id' => $critereMalConfigure->getKey(), 'libelle' => 'C', 'points' => 100, 'ordre' => 3]);

        $service = new PreremplissageCritere($this->fournisseur('0.9000'));

        $resultat = $service->pourCritere($critereMalConfigure, pisteId: 1);

        $this->assertSame('couverture', $resultat['source']);
        $this->assertNull($resultat['valeur_proposee']);
    }

    /**
     * Un critere qui ne declare PAS 'couverture_decisionnelle' comme source
     * de preremplissage n'appelle jamais le contrat et rend 'indisponible'.
     */
    public function test_un_critere_sans_source_de_preremplissage_ne_propose_rien(): void
    {
        $critereLibre = CritereScoring::query()->create([
            'filiale_id' => $this->filiale->getKey(),
            'grille_id' => $this->grille->getKey(),
            'libelle' => 'Libre',
            'ordre' => 3,
        ]);

        $service = new PreremplissageCritere($this->fournisseur('0.9000'));

        $resultat = $service->pourCritere($critereLibre, pisteId: 1);

        $this->assertSame('indisponible', $resultat['source']);
        $this->assertNull($resultat['valeur_proposee']);
    }
}
