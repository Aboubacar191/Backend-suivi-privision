<?php

namespace Tests\Feature\Core\Services;

use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Core\Exceptions\ConflitDonnees;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Groupe;
use Modules\Core\Models\Tiers;
use Modules\Core\Models\Utilisateur;
use Modules\Core\Services\CreationTiers;
use Modules\Core\Services\DetectionDoublonTiers;
use Tests\TestCase;

/**
 * ARCHI-L2 § ADR-L2-03 — RG-21. CA-31, CA-32.
 */
class DetectionDoublonTiersTest extends TestCase
{
    use RefreshDatabase;

    private Filiale $filialeA;

    private Filiale $filialeB;

    private Utilisateur $auteur;

    protected function setUp(): void
    {
        parent::setUp();

        $groupe = Groupe::factory()->create();
        $this->filialeA = Filiale::factory()->for($groupe)->create();
        $this->filialeB = Filiale::factory()->for($groupe)->create();
        $this->auteur = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
    }

    /**
     * CA-31 — nom strictement identique : 409, NON confirmable.
     */
    public function test_nom_identique_dans_la_meme_filiale_refuse_meme_avec_confirmation(): void
    {
        Tiers::factory()->create(['filiale_id' => $this->filialeA->getKey(), 'raison_sociale' => 'Societe Generale CI']);

        $service = app(CreationTiers::class);

        try {
            $service->creer(['raison_sociale' => 'Societe Generale CI'], $this->filialeA->getKey(), true, $this->auteur);
            $this->fail('ConflitDonnees attendue.');
        } catch (ConflitDonnees $exception) {
            $this->assertSame('doublon_nom_identique', $exception->codeMetier);
        }
    }

    /**
     * CA-31 — la comparaison de nom est insensible a la casse et aux
     * espaces multiples (normalisation a l'ecriture, ADR-L2-03 point 1).
     */
    public function test_nom_identique_apres_normalisation_est_detecte(): void
    {
        Tiers::factory()->create(['filiale_id' => $this->filialeA->getKey(), 'raison_sociale' => 'Societe Generale CI']);

        $service = app(DetectionDoublonTiers::class);
        $candidats = $service->detecter($this->filialeA->getKey(), '  societe   generale ci  ', null);

        $this->assertCount(1, $candidats);
        $this->assertSame('nom', $candidats[0]->critere);
    }

    /**
     * CA-32 — un homonyme d'une AUTRE filiale n'est jamais un doublon et
     * n'est jamais revele.
     */
    public function test_homonyme_dans_une_autre_filiale_ne_declenche_aucune_alerte(): void
    {
        Tiers::factory()->create(['filiale_id' => $this->filialeB->getKey(), 'raison_sociale' => 'Societe Generale CI']);

        $service = app(DetectionDoublonTiers::class);
        $candidats = $service->detecter($this->filialeA->getKey(), 'Societe Generale CI', null);

        $this->assertSame([], $candidats);
    }

    /**
     * RCCM seul -> 409 CONFIRMABLE.
     */
    public function test_rccm_identique_seul_est_confirmable(): void
    {
        Tiers::factory()->create(['filiale_id' => $this->filialeA->getKey(), 'rccm' => 'CI-ABJ-2020-B-12345']);

        $service = app(CreationTiers::class);

        try {
            $service->creer(
                ['raison_sociale' => 'Une Autre Raison Sociale', 'rccm' => 'CI-ABJ-2020-B-12345'],
                $this->filialeA->getKey(),
                false,
                $this->auteur,
            );
            $this->fail('ConflitDonnees attendue.');
        } catch (ConflitDonnees $exception) {
            $this->assertSame('doublon_rccm_probable', $exception->codeMetier);
        }

        // Confirmer_doublon=true laisse passer le RCCM...
        $tiers = $service->creer(
            ['raison_sociale' => 'Une Autre Raison Sociale', 'rccm' => 'CI-ABJ-2020-B-12345'],
            $this->filialeA->getKey(),
            true,
            $this->auteur,
        );

        $this->assertSame('CI-ABJ-2020-B-12345', $tiers->rccm);
    }

    /**
     * ADR-L2-03 point (3) — confirmer_doublon NE DESACTIVE JAMAIS le leg
     * nom, meme si le meme appel porte aussi un RCCM confirmable.
     */
    public function test_confirmer_doublon_ne_desactive_jamais_le_leg_nom(): void
    {
        Tiers::factory()->create(['filiale_id' => $this->filialeA->getKey(), 'raison_sociale' => 'Cabinet Ivoire Conseil']);

        $service = app(CreationTiers::class);

        $this->expectException(ConflitDonnees::class);

        $service->creer(['raison_sociale' => 'Cabinet Ivoire Conseil'], $this->filialeA->getKey(), true, $this->auteur);
    }

    /**
     * ADR-L2-03 point (5) — un tiers ARCHIVE ne condamne pas son nom :
     * l'index unique est partiel (WHERE statut <> 'archive').
     */
    public function test_un_tiers_archive_ne_bloque_plus_la_creation_dun_homonyme(): void
    {
        Tiers::factory()->archive()->create(['filiale_id' => $this->filialeA->getKey(), 'raison_sociale' => 'Ancienne Societe']);

        $service = app(CreationTiers::class);
        $tiers = $service->creer(['raison_sociale' => 'Ancienne Societe'], $this->filialeA->getKey(), false, $this->auteur);

        $this->assertSame('Ancienne Societe', $tiers->raison_sociale);
    }

    /**
     * test_de_concurrence_doublon — ADR-L2-03 point (4) : l'index reste le
     * filet de dernier recours. Traduction de la violation SQL 23505,
     * verrouillee directement (une vraie course a deux connexions
     * simultanees n'est pas simulable dans un test synchrone) : voir
     * CreationTiers::estViolationIndexNomIdentique(), methode PUBLIQUE et
     * PURE precisement pour rester testable independamment.
     */
    public function test_la_violation_de_lindex_unique_est_traduite_en_conflit_et_jamais_en_500(): void
    {
        $service = app(CreationTiers::class);

        $exception = new QueryException(
            'pgsql',
            'insert into "core"."tiers" ...',
            [],
            new \PDOException('SQLSTATE[23505]: duplicate key value violates unique constraint "uq_tiers_raison_sociale_active"', 23505)
        );

        $this->assertTrue($service->estViolationIndexNomIdentique($exception));
    }

    public function test_une_autre_violation_sql_nest_pas_traduite_en_doublon(): void
    {
        $service = app(CreationTiers::class);

        $exception = new QueryException(
            'pgsql',
            'insert into "core"."tiers" ...',
            [],
            new \PDOException('SQLSTATE[23503]: foreign key violation', 23503)
        );

        $this->assertFalse($service->estViolationIndexNomIdentique($exception));
    }
}
