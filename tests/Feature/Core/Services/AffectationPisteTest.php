<?php

namespace Tests\Feature\Core\Services;

use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Core\Exceptions\ConflitDonnees;
use Modules\Core\Exceptions\UtilisateurHorsFiliale;
use Modules\Core\Models\AffectationPiste as AffectationPisteModele;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Groupe;
use Modules\Core\Models\Piste;
use Modules\Core\Models\Utilisateur;
use Modules\Core\Services\AffectationPiste;
use Tests\TestCase;

/**
 * ARCHI-L2 § modele_donnees « core_affectation_piste » — RG-02, EF-7.2,
 * EF-7.6. CA-33.
 */
class AffectationPisteTest extends TestCase
{
    use RefreshDatabase;

    private Filiale $filiale;

    private Filiale $autreFiliale;

    private Utilisateur $auteur;

    protected function setUp(): void
    {
        parent::setUp();

        $groupe = Groupe::factory()->create();
        $this->filiale = Filiale::factory()->for($groupe)->create();
        $this->autreFiliale = Filiale::factory()->for($groupe)->create();
        $this->auteur = Utilisateur::factory()->create(['filiale_id' => $this->filiale->getKey()]);
    }

    public function test_definir_porteur_ecrit_laffectation_et_le_denormalise_dans_la_meme_transaction(): void
    {
        $piste = Piste::factory()->create(['filiale_id' => $this->filiale->getKey()]);
        $porteur = Utilisateur::factory()->create(['filiale_id' => $this->filiale->getKey()]);

        app(AffectationPiste::class)->definirPorteur($piste, $porteur, $this->auteur);

        $piste->refresh();
        $this->assertSame($porteur->getKey(), $piste->porteur_id);

        $this->assertSame(1, AffectationPisteModele::query()
            ->where('piste_id', $piste->getKey())
            ->where('role', 'porteur')
            ->whereNull('date_fin')
            ->count());
    }

    /**
     * CA-33 — reaffecter le porteur cloture l'ancienne ligne (date_fin) et
     * en ouvre une nouvelle : EXACTEMENT un porteur actif a tout instant.
     */
    public function test_reaffecter_le_porteur_cloture_lancienne_ligne(): void
    {
        $piste = Piste::factory()->create(['filiale_id' => $this->filiale->getKey()]);
        $premierPorteur = Utilisateur::factory()->create(['filiale_id' => $this->filiale->getKey()]);
        $nouveauPorteur = Utilisateur::factory()->create(['filiale_id' => $this->filiale->getKey()]);

        // RG-22 s'enonce en ECART, jamais en total : « aucune ligne n'est
        // supprimee ». Un total en dur recouplerait l'assertion au nombre de
        // lignes que la fixture pose (BUG-L4-01 : PisteFactory cree desormais
        // l'affectation porteur, comme la production) ; l'ecart, lui, reste
        // vrai quel que soit l'etat initial.
        $lignesAvant = AffectationPisteModele::query()->where('piste_id', $piste->getKey())->count();

        $service = app(AffectationPiste::class);
        $service->definirPorteur($piste, $premierPorteur, $this->auteur);
        $service->definirPorteur($piste, $nouveauPorteur, $this->auteur);

        $this->assertSame(1, AffectationPisteModele::query()
            ->where('piste_id', $piste->getKey())
            ->where('role', 'porteur')
            ->whereNull('date_fin')
            ->count(), 'Un seul porteur ACTIF a la fois.');

        $this->assertSame(
            $lignesAvant + 2,
            AffectationPisteModele::query()->where('piste_id', $piste->getKey())->count(),
            'Aucune ligne supprimee (RG-22) : deux definirPorteur() AJOUTENT exactement deux lignes.'
        );

        $piste->refresh();
        $this->assertSame($nouveauPorteur->getKey(), $piste->porteur_id);
    }

    /**
     * CA-33 — « la base le refuse (index unique partiel) » : deux porteurs
     * actifs simultanes sur la meme piste violent
     * uq_affectation_piste_porteur.
     */
    public function test_deux_porteurs_actifs_simultanes_sont_refuses_par_lindex_unique(): void
    {
        // Le PREMIER porteur actif vient du chemin de creation normal (la
        // piste en porte un des sa creation, comme en production) : la preuve
        // porte sur un etat realiste, pas sur une ligne fabriquee a la main.
        $piste = Piste::factory()->create(['filiale_id' => $this->filiale->getKey()]);
        $secondPorteur = Utilisateur::factory()->create(['filiale_id' => $this->filiale->getKey()]);

        $this->assertSame(1, AffectationPisteModele::query()
            ->where('piste_id', $piste->getKey())
            ->where('role', 'porteur')
            ->whereNull('date_fin')
            ->count(), 'Precondition : la piste porte deja UN porteur actif.');

        $this->expectException(QueryException::class);
        // La violation attendue est celle de l'index partiel « un seul porteur
        // actif par piste », PAS uq_affectation_piste_active (piste_id,
        // utilisateur_id) : $secondPorteur est un autre utilisateur. Un test
        // qui passerait sur l'autre contrainte ne prouverait pas CA-33.
        $this->expectExceptionMessageMatches('/uq_affectation_piste_porteur/');

        // INSERT brut, hors service : preuve que la base elle-meme, pas
        // seulement la discipline applicative, refuse un second porteur actif.
        AffectationPisteModele::query()->create([
            'filiale_id' => $this->filiale->getKey(),
            'piste_id' => $piste->getKey(),
            'utilisateur_id' => $secondPorteur->getKey(),
            'role' => 'porteur',
            'date_debut' => now()->toDateString(),
            'attribue_par' => $this->auteur->getKey(),
        ]);
    }

    /**
     * CA-33 — « un co-commercial d'une autre filiale est refuse ».
     */
    public function test_un_co_commercial_dune_autre_filiale_est_refuse(): void
    {
        $piste = Piste::factory()->create(['filiale_id' => $this->filiale->getKey()]);
        $utilisateurHorsFiliale = Utilisateur::factory()->create(['filiale_id' => $this->autreFiliale->getKey()]);

        $this->expectException(UtilisateurHorsFiliale::class);

        app(AffectationPiste::class)->ajouterCoCommercial($piste, $utilisateurHorsFiliale, $this->auteur);
    }

    public function test_ajouter_un_co_commercial_de_la_meme_filiale_reussit_sans_toucher_le_porteur(): void
    {
        $piste = Piste::factory()->create(['filiale_id' => $this->filiale->getKey()]);
        $coCommercial = Utilisateur::factory()->create(['filiale_id' => $this->filiale->getKey()]);
        $porteurInitial = $piste->porteur_id;

        app(AffectationPiste::class)->ajouterCoCommercial($piste, $coCommercial, $this->auteur);

        $piste->refresh();
        $this->assertSame($porteurInitial, $piste->porteur_id);
        $this->assertSame(1, AffectationPisteModele::query()
            ->where('piste_id', $piste->getKey())
            ->where('utilisateur_id', $coCommercial->getKey())
            ->where('role', 'co_commercial')
            ->whereNull('date_fin')
            ->count());
    }

    /**
     * ADR-L2-03/ADR-L2-06-style « filet de dernier recours » : ajouter DEUX
     * FOIS le meme co-commercial actif viole l'index unique
     * uq_affectation_piste_active, et le SERVICE traduit la violation en
     * 409 — jamais un 500.
     */
    public function test_ajouter_deux_fois_le_meme_co_commercial_actif_est_traduit_en_conflit(): void
    {
        $piste = Piste::factory()->create(['filiale_id' => $this->filiale->getKey()]);
        $coCommercial = Utilisateur::factory()->create(['filiale_id' => $this->filiale->getKey()]);

        $service = app(AffectationPiste::class);
        $service->ajouterCoCommercial($piste, $coCommercial, $this->auteur);

        try {
            $service->ajouterCoCommercial($piste, $coCommercial, $this->auteur);
            $this->fail('ConflitDonnees attendue.');
        } catch (ConflitDonnees $exception) {
            $this->assertSame('transition_statut_interdite', $exception->codeMetier);
        }
    }

    public function test_retirer_un_intervenant_renseigne_date_fin_sans_supprimer_la_ligne(): void
    {
        $piste = Piste::factory()->create(['filiale_id' => $this->filiale->getKey()]);
        $coCommercial = Utilisateur::factory()->create(['filiale_id' => $this->filiale->getKey()]);

        $service = app(AffectationPiste::class);
        $service->ajouterCoCommercial($piste, $coCommercial, $this->auteur);
        $service->retirer($piste, $coCommercial, $this->auteur, 'reaffectation');

        $ligne = AffectationPisteModele::query()
            ->where('piste_id', $piste->getKey())
            ->where('utilisateur_id', $coCommercial->getKey())
            ->first();

        $this->assertNotNull($ligne, 'RG-22 : aucune suppression physique.');
        $this->assertNotNull($ligne->date_fin);
    }
}
