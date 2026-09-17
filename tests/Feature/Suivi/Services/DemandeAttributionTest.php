<?php

namespace Tests\Feature\Suivi\Services;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Core\Exceptions\ConflitDonnees;
use Modules\Core\Exceptions\RefusMetier;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Groupe;
use Modules\Core\Models\Tiers;
use Modules\Core\Models\Utilisateur;
use Modules\Suivi\Models\AffectationCompte;
use Modules\Suivi\Models\DemandeAttribution as DemandeAttributionModele;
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
     * ARB-L3-02 — RG-29 : une seule demande OUVERTE a la fois pour un meme
     * couple (tiers, demandeur, type), verrouillee par l'index unique
     * partiel uq_demande_attribution_en_attente EN BASE. Le service traduit
     * desormais sa violation (23505) en 409 'demande_en_attente_existante',
     * MEME PATRON que AffectationCompte::creerUneLigne — jamais un 500.
     */
    public function test_une_seconde_demande_ouverte_identique_est_rejetee_en_conflit_metier(): void
    {
        $demandeur = Utilisateur::factory()->create(['filiale_id' => $this->filiale->getKey()]);

        $service = app(DemandeAttribution::class);
        $service->demander($this->tiers, $demandeur, 'attribution_compte', null, 'Premiere demande');

        try {
            $service->demander($this->tiers, $demandeur, 'attribution_compte', null, 'Seconde demande, meme couple');
            $this->fail('ConflitDonnees attendue (RG-29) : le second appel ne doit jamais rendre un 500.');
        } catch (ConflitDonnees $exception) {
            $this->assertSame('demande_en_attente_existante', $exception->codeMetier);
        }

        $this->assertSame(
            1,
            DemandeAttributionModele::query()
                ->where('tiers_id', $this->tiers->getKey())
                ->where('demandeur_id', $demandeur->getKey())
                ->where('type', 'attribution_compte')
                ->where('statut', 'en_attente')
                ->count(),
            'Une seule demande en attente doit subsister pour ce couple (RG-29).'
        );
    }

    /**
     * ARB-L3-02 — GRANULARITE DE L'INDEX : uq_demande_attribution_en_attente
     * ne porte que sur (tiers_id, demandeur_id, type). Un MEME demandeur peut
     * donc avoir deux demandes en attente SIMULTANEES sur le MEME tiers si
     * le type differe ('attribution_compte' puis 'ouverture_piste') : ce
     * n'est PAS une collision, et le try/catch ne doit refuser QUE la
     * violation reelle de la contrainte, jamais un cas legitime.
     */
    public function test_deux_types_de_demande_distincts_sur_le_meme_tiers_ne_sont_pas_en_conflit(): void
    {
        $demandeur = Utilisateur::factory()->create(['filiale_id' => $this->filiale->getKey()]);

        $service = app(DemandeAttribution::class);
        $service->demander($this->tiers, $demandeur, 'attribution_compte', null, 'Je veux ce compte');
        $ouverturePiste = $service->demander($this->tiers, $demandeur, 'ouverture_piste', 'co_commercial', 'Je veux entrer sur cette affaire');

        $this->assertSame('en_attente', $ouverturePiste->statut);
        $this->assertSame(
            2,
            DemandeAttributionModele::query()->where('tiers_id', $this->tiers->getKey())->where('demandeur_id', $demandeur->getKey())->count(),
        );
    }
}
