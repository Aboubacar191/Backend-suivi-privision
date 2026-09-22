<?php

namespace Tests\Feature\Pilotage\Services;

use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Modules\Core\Exceptions\DonneeInvalideMetier;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Groupe;
use Modules\Core\Models\Utilisateur;
use Modules\Pilotage\Models\BaremeEntree;
use Modules\Pilotage\Models\EtapeBareme;
use Modules\Pilotage\Services\ActivationBareme;
use Tests\TestCase;

/**
 * EF-P3.1, EF-P3.2, ADR-L5-03 — validation d'un bareme d'entree a
 * l'activation : croissance des probabilites par rang, sans_concurrence >=
 * avec_concurrence, au moins deux etapes.
 */
class ActivationBaremeTest extends TestCase
{
    use RefreshDatabase;

    private ActivationBareme $service;

    private Filiale $filiale;

    private Utilisateur $auteur;

    protected function setUp(): void
    {
        parent::setUp();

        $this->service = new ActivationBareme;

        $groupe = Groupe::factory()->create();
        $this->filiale = Filiale::factory()->for($groupe)->create();
        $this->auteur = Utilisateur::factory()->create(['filiale_id' => $this->filiale->getKey()]);
    }

    private function creerBrouillon(): BaremeEntree
    {
        return BaremeEntree::query()->create([
            'filiale_id' => $this->filiale->getKey(),
            'auteur_id' => $this->auteur->getKey(),
            'version' => 1,
            'statut' => 'brouillon',
        ]);
    }

    private function ajouterEtape(BaremeEntree $bareme, int $rang, string $avec, string $sans): EtapeBareme
    {
        return EtapeBareme::query()->create([
            'filiale_id' => $this->filiale->getKey(),
            'bareme_id' => $bareme->getKey(),
            'rang' => $rang,
            'libelle' => "Etape {$rang}",
            'proba_avec_concurrence' => $avec,
            'proba_sans_concurrence' => $sans,
        ]);
    }

    public function test_active_un_bareme_croissant_et_coherent(): void
    {
        $bareme = $this->creerBrouillon();
        $this->ajouterEtape($bareme, 1, '0.0500', '0.0500');
        $this->ajouterEtape($bareme, 2, '0.3000', '0.4000');
        $this->ajouterEtape($bareme, 3, '0.9000', '0.9000');

        $active = $this->service->activer($bareme, $this->auteur);

        $this->assertSame('actif', $active->statut);
        $this->assertNotNull($active->date_effet);
    }

    public function test_refuse_un_bareme_a_une_seule_etape(): void
    {
        $bareme = $this->creerBrouillon();
        $this->ajouterEtape($bareme, 1, '0.0500', '0.9000');

        $this->expectException(DonneeInvalideMetier::class);

        try {
            $this->service->activer($bareme, $this->auteur);
        } catch (DonneeInvalideMetier $exception) {
            $this->assertSame('bareme_incoherent', $exception->codeMetier);

            throw $exception;
        }
    }

    /**
     * EF-P3.2 — sans_concurrence >= avec_concurrence sur CHAQUE etape :
     * contrainte de LIGNE, deja portee EN BASE par
     * chk_etape_bareme_probas (docs/schema-donnees.md ligne 542) — elle ne
     * depend que de la ligne, donc rien n'oblige a la reporter en service.
     * Ce test prouve qu'ELLE refuse, avant meme d'atteindre
     * ActivationBareme : Pilotage\Services\ActivationBareme reverifie
     * QUAND MEME la meme regle (verifierCroissancePourRangEtBornes), en
     * SECOND filet, pour le cas ou une ligne serait ecrite hors service —
     * ce chemin-la est donc INATTEIGNABLE par une insertion Eloquent
     * valide, exactement comme voulu.
     */
    public function test_le_check_en_base_refuse_une_etape_ou_sans_concurrence_est_inferieur_a_avec_concurrence(): void
    {
        $bareme = $this->creerBrouillon();

        $this->expectException(QueryException::class);
        $this->expectExceptionMessage('chk_etape_bareme_probas');

        $this->ajouterEtape($bareme, 1, '0.5000', '0.4000');
    }

    /**
     * EF-P3.2 — croissance par rang : le rang 2 ne peut pas regresser sous
     * le rang 1.
     */
    public function test_refuse_une_probabilite_decroissante_par_rang(): void
    {
        $bareme = $this->creerBrouillon();
        $this->ajouterEtape($bareme, 1, '0.5000', '0.6000');
        $this->ajouterEtape($bareme, 2, '0.3000', '0.9000');

        $this->expectException(DonneeInvalideMetier::class);

        try {
            $this->service->activer($bareme, $this->auteur);
        } catch (DonneeInvalideMetier $exception) {
            $this->assertSame('bareme_incoherent', $exception->codeMetier);

            throw $exception;
        }
    }

    /**
     * ADR-L5-03 point (2) — l'index unique partiel uq_bareme_entree_actif
     * INTERDIT deux versions 'actif' simultanees pour une meme filiale, quel
     * que soit le chemin d'ecriture. Preuve DIRECTE contre PostgreSQL reel :
     * une seconde ligne posee 'actif' par un chemin qui NE PASSE PAS par
     * ActivationBareme (donc sans son etape d'archivage automatique — le cas
     * d'une ecriture concurrente qui n'a pas encore vu la premiere activation
     * se commiter) est refusee EN BASE avec le nom de la contrainte dans le
     * message, jamais silencieusement acceptee.
     */
    public function test_lindex_unique_partiel_refuse_deux_versions_actif_pour_la_meme_filiale(): void
    {
        $premier = $this->creerBrouillon();
        $this->ajouterEtape($premier, 1, '0.0500', '0.0500');
        $this->ajouterEtape($premier, 2, '0.9000', '0.9000');
        $this->service->activer($premier, $this->auteur);

        $second = BaremeEntree::query()->create([
            'filiale_id' => $this->filiale->getKey(),
            'auteur_id' => $this->auteur->getKey(),
            'version' => 2,
            'statut' => 'brouillon',
        ]);

        $this->expectException(QueryException::class);
        $this->expectExceptionMessage('uq_bareme_entree_actif');

        DB::statement("UPDATE pilotage.bareme_entree SET statut = 'actif', date_effet = CURRENT_DATE WHERE id = ?", [$second->getKey()]);
    }

    /**
     * Le SERVICE, lui, ne rencontre JAMAIS cette collision en usage
     * SEQUENTIEL normal : chaque activation archive d'abord l'ancienne
     * version active avant d'activer la nouvelle (ADR-L5-03), dans la MEME
     * transaction — deux activations successives ne produisent donc jamais
     * de 500, et la traduction 409 'version_figee' (code mort en usage
     * sequentiel, filet reel en cas de concurrence) reste couverte par
     * lecture de code : Modules\Pilotage\Services\ActivationBareme::activer(),
     * bloc catch (QueryException).
     */
    public function test_deux_activations_sequentielles_ne_provoquent_jamais_de_collision(): void
    {
        $premier = $this->creerBrouillon();
        $this->ajouterEtape($premier, 1, '0.0500', '0.0500');
        $this->ajouterEtape($premier, 2, '0.9000', '0.9000');
        $this->service->activer($premier, $this->auteur);

        $second = BaremeEntree::query()->create([
            'filiale_id' => $this->filiale->getKey(),
            'auteur_id' => $this->auteur->getKey(),
            'version' => 2,
            'statut' => 'brouillon',
        ]);
        $this->ajouterEtape($second, 1, '0.1000', '0.1000');
        $this->ajouterEtape($second, 2, '0.8000', '0.8000');

        $this->service->activer($second, $this->auteur);

        $premier->refresh();
        $second->refresh();
        $this->assertSame('archive', $premier->statut);
        $this->assertSame('actif', $second->statut);
    }
}
