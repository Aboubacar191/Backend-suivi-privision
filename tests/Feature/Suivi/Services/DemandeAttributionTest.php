<?php

namespace Tests\Feature\Suivi\Services;

use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Core\Exceptions\ConflitDonnees;
use Modules\Core\Exceptions\RefusMetier;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Groupe;
use Modules\Core\Models\Tiers;
use Modules\Core\Models\Utilisateur;
use Modules\Suivi\Models\AffectationCompte;
use Modules\Suivi\Services\DemandeAttribution;
use Tests\TestCase;

/**
 * ARCHI-L3 § conventions.structure_des_services_de_L3 — EF-5.7, RG-29.
 * « L'approbation ne cree rien » et « un demandeur ne decide pas de sa
 * propre demande » n'ont AUCUNE contrainte de base : leur seul filet est ce
 * test.
 */
class DemandeAttributionTest extends TestCase
{
    use RefreshDatabase;

    private Filiale $filiale;

    private Tiers $tiers;

    protected function setUp(): void
    {
        parent::setUp();

        $groupe = Groupe::factory()->create();
        $this->filiale = Filiale::factory()->for($groupe)->create();
        $this->tiers = Tiers::factory()->create(['filiale_id' => $this->filiale->getKey()]);
    }

    public function test_lapprobation_nautorise_et_ne_cree_aucune_affectation(): void
    {
        $demandeur = Utilisateur::factory()->create(['filiale_id' => $this->filiale->getKey()]);
        $decideur = Utilisateur::factory()->create(['filiale_id' => $this->filiale->getKey()]);

        $service = app(DemandeAttribution::class);
        $demande = $service->demander($this->tiers, $demandeur, 'attribution_compte', null, 'Je souhaite ce compte');

        $service->approuver($demande, $decideur, 'Accorde');

        $demande->refresh();
        $this->assertSame('approuvee', $demande->statut);
        $this->assertSame($decideur->getKey(), $demande->decideur_id);
        $this->assertNotNull($demande->decide_at);
        $this->assertSame(
            0,
            AffectationCompte::query()->where('tiers_id', $this->tiers->getKey())->count(),
            "L'approbation ne cree AUCUNE affectation par elle-meme (schema-donnees.md lignes 488-489)."
        );
    }

    /**
     * « Un demandeur ne decide jamais de sa propre demande. »
     */
    public function test_un_demandeur_ne_peut_pas_decider_de_sa_propre_demande(): void
    {
        $demandeur = Utilisateur::factory()->create(['filiale_id' => $this->filiale->getKey()]);

        $service = app(DemandeAttribution::class);
        $demande = $service->demander($this->tiers, $demandeur, 'attribution_compte', null, 'Justification');

        try {
            $service->approuver($demande, $demandeur);
            $this->fail('RefusMetier attendue.');
        } catch (RefusMetier $exception) {
            $this->assertSame('decideur_est_le_demandeur', $exception->codeMetier);
        }

        $demande->refresh();
        $this->assertSame('en_attente', $demande->statut);
    }

    public function test_une_demande_deja_decidee_ne_peut_pas_etre_redecidee(): void
    {
        $demandeur = Utilisateur::factory()->create(['filiale_id' => $this->filiale->getKey()]);
        $decideur = Utilisateur::factory()->create(['filiale_id' => $this->filiale->getKey()]);

        $service = app(DemandeAttribution::class);
        $demande = $service->demander($this->tiers, $demandeur, 'attribution_compte', null, 'Justification');
        $service->refuser($demande, $decideur, 'Non retenu');

        try {
            $service->approuver($demande, $decideur);
            $this->fail('ConflitDonnees attendue.');
        } catch (ConflitDonnees $exception) {
            $this->assertSame('demande_deja_decidee', $exception->codeMetier);
        }
    }

    /**
     * RG-29 — une seule demande OUVERTE a la fois pour un meme couple
     * (tiers, demandeur, type) : index unique partiel EN BASE.
     */
    public function test_une_seconde_demande_ouverte_identique_est_rejetee_par_le_check_de_base(): void
    {
        $demandeur = Utilisateur::factory()->create(['filiale_id' => $this->filiale->getKey()]);

        $service = app(DemandeAttribution::class);
        $service->demander($this->tiers, $demandeur, 'attribution_compte', null, 'Premiere demande');

        $this->expectException(QueryException::class);

        $service->demander($this->tiers, $demandeur, 'attribution_compte', null, 'Seconde demande, meme couple');
    }
}
