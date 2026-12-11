<?php

namespace Tests\Feature\Suivi\Services;

use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Core\Exceptions\ConflitDonnees;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Groupe;
use Modules\Core\Models\Tiers;
use Modules\Core\Models\Utilisateur;
use Modules\Suivi\Models\AffectationCompte as AffectationCompteModele;
use Modules\Suivi\Services\AffectationCompte;
use Tests\TestCase;

/**
 * ARCHI-L3 § ADR-L3-05 — RG-27 (un seul titulaire ACTIF par tiers), RG-28
 * (objectif/echeance obligatoires, EN BASE).
 */
class AffectationCompteTest extends TestCase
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

    public function test_affecter_cree_une_ligne_active(): void
    {
        $tiers = Tiers::factory()->create(['filiale_id' => $this->filiale->getKey()]);
        $commercial = Utilisateur::factory()->create(['filiale_id' => $this->filiale->getKey()]);

        $creees = app(AffectationCompte::class)->affecter(
            [$tiers->getKey()],
            $commercial,
            $this->auteur,
            objectif: 'Prospecter et signer un contrat cadre',
            echeance: now()->addMonth()->toDateString(),
        );

        $this->assertCount(1, $creees);
        $this->assertSame('affectee', $creees[0]->statut);
        $this->assertDatabaseHas('suivi_affectation_compte', [
            'tiers_id' => $tiers->getKey(),
            'commercial_id' => $commercial->getKey(),
            'statut' => 'affectee',
        ]);
    }

    /**
     * RG-28 EN BASE : objectif vide (btrim) rejete par le CHECK, meme si
     * aucune FormRequest n'intervient (couche HTTP hors perimetre).
     */
    public function test_objectif_vide_est_rejete_par_le_check_de_base(): void
    {
        $tiers = Tiers::factory()->create(['filiale_id' => $this->filiale->getKey()]);
        $commercial = Utilisateur::factory()->create(['filiale_id' => $this->filiale->getKey()]);

        $this->expectException(QueryException::class);

        app(AffectationCompte::class)->affecter(
            [$tiers->getKey()],
            $commercial,
            $this->auteur,
            objectif: '   ',
            echeance: now()->addMonth()->toDateString(),
        );
    }

    /**
     * RG-27 — deux affectations SIMULTANEES du meme tiers a deux
     * commerciaux : une seule reussit, la seconde rend un 409
     * 'compte_deja_detenu' et JAMAIS un 500.
     */
    public function test_deux_affectations_concurrentes_du_meme_tiers_une_seule_reussit(): void
    {
        $tiers = Tiers::factory()->create(['filiale_id' => $this->filiale->getKey()]);
        $commercialA = Utilisateur::factory()->create(['filiale_id' => $this->filiale->getKey()]);
        $commercialB = Utilisateur::factory()->create(['filiale_id' => $this->filiale->getKey()]);

        $service = app(AffectationCompte::class);

        $service->affecter([$tiers->getKey()], $commercialA, $this->auteur, 'Objectif A', now()->addMonth()->toDateString());

        try {
            $service->affecter([$tiers->getKey()], $commercialB, $this->auteur, 'Objectif B', now()->addMonth()->toDateString());
            $this->fail('ConflitDonnees attendue (RG-27).');
        } catch (ConflitDonnees $exception) {
            $this->assertSame('compte_deja_detenu', $exception->codeMetier);
        }

        $this->assertSame(
            1,
            AffectationCompteModele::query()->where('tiers_id', $tiers->getKey())->actives()->count(),
            'Un seul titulaire actif doit subsister (RG-27).'
        );
    }

    /**
     * Creation en LOT, ATOMIQUE : si l'un des tiers est deja detenu, AUCUNE
     * des affectations du lot n'est creee.
     */
    public function test_lot_echoue_en_entier_si_un_seul_tiers_est_deja_detenu(): void
    {
        $tiersDejaDetenu = Tiers::factory()->create(['filiale_id' => $this->filiale->getKey()]);
        $tiersLibre1 = Tiers::factory()->create(['filiale_id' => $this->filiale->getKey()]);
        $tiersLibre2 = Tiers::factory()->create(['filiale_id' => $this->filiale->getKey()]);
        $commercial = Utilisateur::factory()->create(['filiale_id' => $this->filiale->getKey()]);
        $autreCommercial = Utilisateur::factory()->create(['filiale_id' => $this->filiale->getKey()]);

        $service = app(AffectationCompte::class);
        $service->affecter([$tiersDejaDetenu->getKey()], $autreCommercial, $this->auteur, 'Deja pris', now()->addMonth()->toDateString());

        try {
            $service->affecter(
                [$tiersLibre1->getKey(), $tiersLibre2->getKey(), $tiersDejaDetenu->getKey()],
                $commercial,
                $this->auteur,
                'Lot',
                now()->addMonth()->toDateString(),
            );
            $this->fail('ConflitDonnees attendue.');
        } catch (ConflitDonnees) {
            // attendu
        }

        $this->assertDatabaseMissing('suivi_affectation_compte', ['tiers_id' => $tiersLibre1->getKey()]);
        $this->assertDatabaseMissing('suivi_affectation_compte', ['tiers_id' => $tiersLibre2->getKey()]);
        $this->assertSame(
            1,
            AffectationCompteModele::query()->where('tiers_id', $tiersDejaDetenu->getKey())->count(),
            'Un succes partiel serait un echec du contrat.'
        );
    }

    /**
     * ADR-L3-05 point 3 — reaffecter = CLOTURER PUIS CREER, jamais un UPDATE
     * de commercial_id : l'historique du portefeuille est la seule trace.
     */
    public function test_reaffecter_cloture_lancienne_ligne_et_en_cree_une_nouvelle(): void
    {
        $tiers = Tiers::factory()->create(['filiale_id' => $this->filiale->getKey()]);
        $commercialSortant = Utilisateur::factory()->create(['filiale_id' => $this->filiale->getKey()]);
        $commercialEntrant = Utilisateur::factory()->create(['filiale_id' => $this->filiale->getKey()]);

        $service = app(AffectationCompte::class);
        [$ancienne] = $service->affecter([$tiers->getKey()], $commercialSortant, $this->auteur, 'Objectif', now()->addMonth()->toDateString());

        $nouvelle = $service->reaffecter($ancienne, $commercialEntrant, $this->auteur, transfererPistes: false);

        $ancienne->refresh();
        $this->assertSame('reaffectee', $ancienne->statut);
        $this->assertNotNull($ancienne->cloture_at);
        $this->assertSame($commercialSortant->getKey(), $ancienne->commercial_id, 'commercial_id de la ligne cloturee ne doit JAMAIS etre ecrase.');
        $this->assertSame($commercialEntrant->getKey(), $nouvelle->commercial_id);
        $this->assertSame('affectee', $nouvelle->statut);
        $this->assertSame(2, AffectationCompteModele::query()->where('tiers_id', $tiers->getKey())->count());
    }

    public function test_cloturer_une_affectation_deja_cloturee_est_refuse(): void
    {
        $tiers = Tiers::factory()->create(['filiale_id' => $this->filiale->getKey()]);
        $commercial = Utilisateur::factory()->create(['filiale_id' => $this->filiale->getKey()]);

        $service = app(AffectationCompte::class);
        [$affectation] = $service->affecter([$tiers->getKey()], $commercial, $this->auteur, 'Objectif', now()->addMonth()->toDateString());

        $service->cloturer($affectation, 'cloturee_succes', $this->auteur, 'Signe');

        try {
            $service->cloturer($affectation, 'cloturee_succes', $this->auteur, 'Rejoue');
            $this->fail('ConflitDonnees attendue.');
        } catch (ConflitDonnees $exception) {
            $this->assertSame('affectation_deja_cloturee', $exception->codeMetier);
        }
    }
}
