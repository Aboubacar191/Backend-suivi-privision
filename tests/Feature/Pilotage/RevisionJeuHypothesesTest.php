<?php

namespace Tests\Feature\Pilotage;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Modules\Core\Exceptions\ConflitDonnees;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Groupe;
use Modules\Core\Models\Utilisateur;
use Modules\Pilotage\Models\HypotheseLigne;
use Modules\Pilotage\Models\JeuHypotheses;
use Modules\Pilotage\Models\LigneOffre;
use Modules\Pilotage\Models\RepartitionCommercial;
use Modules\Pilotage\Models\RepartitionMensuelle;
use Modules\Pilotage\Services\AgregatJeuHypotheses;
use Modules\Pilotage\Services\CalculCascade;
use Modules\Pilotage\Services\EnregistrementCascade;
use Modules\Pilotage\Services\RevisionJeuHypotheses;
use Tests\Support\CreeLesRoles;
use Tests\TestCase;

/**
 * EF-P6.6 (revision d'un jeu actif, l'ancien restant consultable), EF-P6.7
 * (duplication sur la periode suivante) — UNE SEULE implementation pour les
 * deux besoins (ADR-L6-04).
 */
class RevisionJeuHypothesesTest extends TestCase
{
    use CreeLesRoles;
    use RefreshDatabase;

    private RevisionJeuHypotheses $service;

    private Filiale $filiale;

    private LigneOffre $ligneOffre;

    protected function setUp(): void
    {
        parent::setUp();

        $this->creeLesRoles();

        $this->service = new RevisionJeuHypotheses(new AgregatJeuHypotheses(new EnregistrementCascade(new CalculCascade)));

        $groupe = Groupe::factory()->create();
        $this->filiale = Filiale::factory()->for($groupe)->create();
        $this->ligneOffre = LigneOffre::query()->create(['filiale_id' => $this->filiale->getKey(), 'libelle' => 'Etudes']);
    }

    /**
     * Les lignes filles sont creees pendant que le jeu est encore
     * 'brouillon' (le trigger trg_*_gel, famille 2 d'ADR-L6-05, refuse tout
     * INSERT des que le parent ne l'est plus), PUIS le jeu est active par
     * une mise a jour directe.
     */
    private function creerJeuSourceActif(): JeuHypotheses
    {
        $jeu = JeuHypotheses::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'date_debut' => '2026-01-01',
            'date_fin' => '2026-02-28',
        ]);

        HypotheseLigne::query()->create([
            'filiale_id' => $this->filiale->getKey(),
            'jeu_id' => $jeu->getKey(),
            'ligne_offre_id' => $this->ligneOffre->getKey(),
            'part' => '1.0000',
            'ticket_moyen' => 10_000_000,
        ]);

        RepartitionMensuelle::query()->create([
            'filiale_id' => $this->filiale->getKey(),
            'jeu_id' => $jeu->getKey(),
            'mois' => '2026-01-01',
            'poids' => '0.6000',
        ]);
        RepartitionMensuelle::query()->create([
            'filiale_id' => $this->filiale->getKey(),
            'jeu_id' => $jeu->getKey(),
            'mois' => '2026-02-01',
            'poids' => '0.4000',
        ]);

        $commercial = Utilisateur::factory()->create(['filiale_id' => $this->filiale->getKey()]);
        $commercial->assignRole('commercial');
        RepartitionCommercial::query()->create([
            'filiale_id' => $this->filiale->getKey(),
            'jeu_id' => $jeu->getKey(),
            'utilisateur_id' => $commercial->getKey(),
            'part' => '1.0000',
        ]);

        $jeu->update(['statut' => 'actif', 'valide_par' => $commercial->getKey(), 'valide_at' => Carbon::now()]);

        return $jeu->refresh();
    }

    public function test_reviser_cree_un_nouveau_jeu_brouillon_portant_revision_de_id(): void
    {
        $source = $this->creerJeuSourceActif();

        $revision = $this->service->reviser($source);

        $this->assertNotSame($source->getKey(), $revision->getKey());
        $this->assertSame('brouillon', $revision->statut);
        $this->assertSame($source->getKey(), $revision->revision_de_id);
    }

    public function test_reviser_copie_integralement_les_lignes_filles(): void
    {
        $source = $this->creerJeuSourceActif();

        $revision = $this->service->reviser($source);

        $this->assertSame(1, HypotheseLigne::query()->where('jeu_id', $revision->getKey())->count());
        $this->assertSame(2, RepartitionMensuelle::query()->where('jeu_id', $revision->getKey())->count());
        $this->assertSame(1, RepartitionCommercial::query()->where('jeu_id', $revision->getKey())->count());
    }

    public function test_reviser_laisse_lancien_jeu_inchange_et_consultable(): void
    {
        $source = $this->creerJeuSourceActif();

        $this->service->reviser($source);

        $source->refresh();

        $this->assertSame('actif', $source->statut);
        $this->assertSame(1, HypotheseLigne::query()->where('jeu_id', $source->getKey())->count());
    }

    /**
     * GARDE AJOUTEE le 26/10/2026 (ECART-L6-02 ferme) : EF-P6.6 parle de
     * « verrouiller un jeu ACTIF » — un brouillon n'a pas besoin d'etre
     * revise, il se modifie directement (PATCH, ECART-L6-01).
     */
    public function test_reviser_refuse_un_jeu_source_non_actif(): void
    {
        $source = JeuHypotheses::factory()->create(['filiale_id' => $this->filiale->getKey(), 'statut' => 'brouillon']);

        $this->expectException(ConflitDonnees::class);

        try {
            $this->service->reviser($source);
        } catch (ConflitDonnees $exception) {
            $this->assertSame('jeu_non_actif', $exception->codeMetier);

            throw $exception;
        }
    }

    public function test_dupliquer_sur_la_periode_suivante_cree_un_jeu_sans_revision_de_id_avec_les_dates_decalees(): void
    {
        $source = $this->creerJeuSourceActif();

        $duplication = $this->service->dupliquerSurLaPeriodeSuivante(
            $source,
            Carbon::parse('2026-03-01'),
            Carbon::parse('2026-04-30'),
        );

        $this->assertNull($duplication->revision_de_id);
        $this->assertSame('2026-03-01', $duplication->date_debut->toDateString());
        $this->assertSame('2026-04-30', $duplication->date_fin->toDateString());
        $this->assertSame('brouillon', $duplication->statut);

        $moisCopies = RepartitionMensuelle::query()->where('jeu_id', $duplication->getKey())->orderBy('mois')->pluck('mois')->map(fn ($m) => $m->toDateString())->all();
        $this->assertSame(['2026-03-01', '2026-04-01'], $moisCopies);
    }
}
