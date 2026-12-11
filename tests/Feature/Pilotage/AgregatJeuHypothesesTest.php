<?php

namespace Tests\Feature\Pilotage;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Core\Exceptions\ConflitDonnees;
use Modules\Core\Exceptions\DonneeInvalideMetier;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Groupe;
use Modules\Core\Models\Utilisateur;
use Modules\Pilotage\Models\CascadeCalculee;
use Modules\Pilotage\Models\HypotheseLigne;
use Modules\Pilotage\Models\JeuHypotheses;
use Modules\Pilotage\Models\LigneOffre;
use Modules\Pilotage\Models\RepartitionCommercial;
use Modules\Pilotage\Models\RepartitionMensuelle;
use Modules\Pilotage\Services\AgregatJeuHypotheses;
use Modules\Pilotage\Services\CalculCascade;
use Modules\Pilotage\Services\EnregistrementCascade;
use Tests\Support\CreeLesRoles;
use Tests\TestCase;

/**
 * ADR-L6-04 — SEUL POINT D'ECRITURE de jeu_hypotheses et de ses trois tables
 * filles. Ecriture EN AGREGAT, EN UNE TRANSACTION : trois controles de somme
 * (en DIX-MILLIEMES ENTIERS) et quatre controles de completude, A CHAQUE
 * ECRITURE (reponse a BUG-L5-01).
 */
class AgregatJeuHypothesesTest extends TestCase
{
    use CreeLesRoles;
    use RefreshDatabase;

    private AgregatJeuHypotheses $service;

    private Filiale $filiale;

    private Utilisateur $commercial;

    private LigneOffre $ligneOffreA;

    private LigneOffre $ligneOffreB;

    protected function setUp(): void
    {
        parent::setUp();

        $this->creeLesRoles();

        $this->service = new AgregatJeuHypotheses(new EnregistrementCascade(new CalculCascade));

        $groupe = Groupe::factory()->create();
        $this->filiale = Filiale::factory()->for($groupe)->create();
        $this->commercial = Utilisateur::factory()->create(['filiale_id' => $this->filiale->getKey()]);
        $this->commercial->assignRole('commercial');

        $this->ligneOffreA = LigneOffre::query()->create([
            'filiale_id' => $this->filiale->getKey(),
            'libelle' => 'Etudes',
        ]);
        $this->ligneOffreB = LigneOffre::query()->create([
            'filiale_id' => $this->filiale->getKey(),
            'libelle' => 'Conseil',
        ]);
    }

    /**
     * @return array<string, string|int>
     */
    private function entete(): array
    {
        return [
            'filiale_id' => $this->filiale->getKey(),
            'libelle' => 'Objectifs 2026',
            'date_debut' => '2026-01-01',
            'date_fin' => '2026-02-28',
            'objectif_ca' => 400_000_000,
            'taux_closing' => '0.2500',
            'taux_piste_offre' => '0.5000',
            'rdv_moyens_par_offre' => '3.0',
        ];
    }

    /**
     * @return list<array{ligne_offre_id: int, part: string, ticket_moyen: int}>
     */
    private function lignesValides(): array
    {
        return [
            ['ligne_offre_id' => $this->ligneOffreA->getKey(), 'part' => '0.6000', 'ticket_moyen' => 25_000_000],
            ['ligne_offre_id' => $this->ligneOffreB->getKey(), 'part' => '0.4000', 'ticket_moyen' => 15_000_000],
        ];
    }

    /**
     * @return list<array{mois: string, poids: string}>
     */
    private function repartitionMensuelleValide(): array
    {
        return [
            ['mois' => '2026-01-01', 'poids' => '0.5000'],
            ['mois' => '2026-02-01', 'poids' => '0.5000'],
        ];
    }

    public function test_creer_ecrit_lentete_et_les_trois_tables_filles_dans_une_transaction(): void
    {
        $jeu = $this->service->creer($this->entete(), $this->lignesValides(), $this->repartitionMensuelleValide(), []);

        $this->assertNotNull($jeu->getKey());
        $this->assertSame('brouillon', $jeu->statut);
        $this->assertSame(2, HypotheseLigne::query()->where('jeu_id', $jeu->getKey())->count());
        $this->assertSame(2, RepartitionMensuelle::query()->where('jeu_id', $jeu->getKey())->count());
        $this->assertSame(0, RepartitionCommercial::query()->where('jeu_id', $jeu->getKey())->count());
    }

    public function test_la_repartition_par_commercial_vide_est_acceptee(): void
    {
        // EF-P6.4 est Should : zero ligne est valide.
        $jeu = $this->service->creer($this->entete(), $this->lignesValides(), $this->repartitionMensuelleValide(), []);

        $this->assertNotNull($jeu->getKey());
    }

    public function test_une_seule_part_de_commercial_a_40_pour_cent_est_refusee(): void
    {
        $this->expectException(DonneeInvalideMetier::class);

        try {
            $this->service->creer(
                $this->entete(),
                $this->lignesValides(),
                $this->repartitionMensuelleValide(),
                [['utilisateur_id' => $this->commercial->getKey(), 'part' => '0.4000']],
            );
        } catch (DonneeInvalideMetier $exception) {
            $this->assertSame('somme_parts_commerciaux_invalide', $exception->codeMetier);

            throw $exception;
        }
    }

    public function test_une_repartition_commerciale_complete_a_100_pour_cent_est_acceptee(): void
    {
        $autreCommercial = Utilisateur::factory()->create(['filiale_id' => $this->filiale->getKey()]);
        $autreCommercial->assignRole('commercial');

        $jeu = $this->service->creer(
            $this->entete(),
            $this->lignesValides(),
            $this->repartitionMensuelleValide(),
            [
                ['utilisateur_id' => $this->commercial->getKey(), 'part' => '0.5000'],
                ['utilisateur_id' => $autreCommercial->getKey(), 'part' => '0.5000'],
            ],
        );

        $this->assertSame(2, RepartitionCommercial::query()->where('jeu_id', $jeu->getKey())->count());
    }

    public function test_somme_des_parts_de_lignes_a_97_pour_cent_est_refusee(): void
    {
        $lignes = [
            ['ligne_offre_id' => $this->ligneOffreA->getKey(), 'part' => '0.5700', 'ticket_moyen' => 25_000_000],
            ['ligne_offre_id' => $this->ligneOffreB->getKey(), 'part' => '0.4000', 'ticket_moyen' => 15_000_000],
        ];

        try {
            $this->service->creer($this->entete(), $lignes, $this->repartitionMensuelleValide(), []);
            $this->fail('La somme des parts a 97 % aurait du etre refusee.');
        } catch (DonneeInvalideMetier $exception) {
            $this->assertSame('somme_parts_lignes_invalide', $exception->codeMetier);
        }
    }

    public function test_somme_des_poids_mensuels_a_103_pour_cent_est_refusee(): void
    {
        $repartition = [
            ['mois' => '2026-01-01', 'poids' => '0.5300'],
            ['mois' => '2026-02-01', 'poids' => '0.5000'],
        ];

        try {
            $this->service->creer($this->entete(), $this->lignesValides(), $repartition, []);
            $this->fail('La somme des poids a 103 % aurait du etre refusee.');
        } catch (DonneeInvalideMetier $exception) {
            $this->assertSame('somme_poids_mensuels_invalide', $exception->codeMetier);
        }
    }

    public function test_une_repartition_mensuelle_incomplete_est_refusee(): void
    {
        // Periode de deux mois (janvier-fevrier) mais un seul mois fourni.
        $repartition = [
            ['mois' => '2026-01-01', 'poids' => '1.0000'],
        ];

        try {
            $this->service->creer($this->entete(), $this->lignesValides(), $repartition, []);
            $this->fail('Onze mois pour une periode de douze aurait du etre refuse.');
        } catch (DonneeInvalideMetier $exception) {
            $this->assertSame('mois_manquants', $exception->codeMetier);
        }
    }

    public function test_une_ligne_visant_une_ligne_offre_inactive_est_refusee(): void
    {
        $this->ligneOffreB->update(['actif' => false]);

        try {
            $this->service->creer($this->entete(), $this->lignesValides(), $this->repartitionMensuelleValide(), []);
            $this->fail("Une ligne d'offre inactive aurait du etre refusee.");
        } catch (DonneeInvalideMetier $exception) {
            $this->assertSame('ligne_offre_inactive', $exception->codeMetier);
        }
    }

    public function test_une_ligne_visant_une_ligne_offre_dune_autre_filiale_est_refusee(): void
    {
        $autreGroupe = Groupe::factory()->create();
        $autreFiliale = Filiale::factory()->for($autreGroupe)->create();
        $ligneOffreEtrangere = LigneOffre::query()->create(['filiale_id' => $autreFiliale->getKey(), 'libelle' => 'Etrangere']);

        $lignes = [
            ['ligne_offre_id' => $ligneOffreEtrangere->getKey(), 'part' => '1.0000', 'ticket_moyen' => 10_000_000],
        ];

        try {
            $this->service->creer($this->entete(), $lignes, $this->repartitionMensuelleValide(), []);
            $this->fail("Une ligne d'offre d'une autre filiale aurait du etre refusee.");
        } catch (DonneeInvalideMetier $exception) {
            $this->assertSame('ligne_offre_inactive', $exception->codeMetier);
        }
    }

    public function test_un_commercial_hors_filiale_est_refuse(): void
    {
        $autreGroupe = Groupe::factory()->create();
        $autreFiliale = Filiale::factory()->for($autreGroupe)->create();
        $commercialEtranger = Utilisateur::factory()->create(['filiale_id' => $autreFiliale->getKey()]);
        $commercialEtranger->assignRole('commercial');

        try {
            $this->service->creer(
                $this->entete(),
                $this->lignesValides(),
                $this->repartitionMensuelleValide(),
                [['utilisateur_id' => $commercialEtranger->getKey(), 'part' => '1.0000']],
            );
            $this->fail('Un commercial hors filiale aurait du etre refuse.');
        } catch (DonneeInvalideMetier $exception) {
            $this->assertSame('commercial_hors_filiale', $exception->codeMetier);
        }
    }

    public function test_un_utilisateur_sans_role_commercial_est_refuse(): void
    {
        $nonCommercial = Utilisateur::factory()->create(['filiale_id' => $this->filiale->getKey()]);
        $nonCommercial->assignRole('dg_filiale');

        try {
            $this->service->creer(
                $this->entete(),
                $this->lignesValides(),
                $this->repartitionMensuelleValide(),
                [['utilisateur_id' => $nonCommercial->getKey(), 'part' => '1.0000']],
            );
            $this->fail('Un utilisateur sans role commercial aurait du etre refuse.');
        } catch (DonneeInvalideMetier $exception) {
            $this->assertSame('commercial_hors_filiale', $exception->codeMetier);
        }
    }

    public function test_modifier_un_brouillon_remplace_integralement_lagregat(): void
    {
        $jeu = $this->service->creer($this->entete(), $this->lignesValides(), $this->repartitionMensuelleValide(), []);
        $premiereLigneId = HypotheseLigne::query()->where('jeu_id', $jeu->getKey())->first()->getKey();

        $nouvellesLignes = [
            ['ligne_offre_id' => $this->ligneOffreA->getKey(), 'part' => '1.0000', 'ticket_moyen' => 30_000_000],
        ];

        $jeuModifie = $this->service->modifier($jeu, $this->entete(), $nouvellesLignes, $this->repartitionMensuelleValide(), []);

        $lignesRestantes = HypotheseLigne::query()->where('jeu_id', $jeuModifie->getKey())->get();

        $this->assertCount(1, $lignesRestantes);
        $this->assertNotSame($premiereLigneId, $lignesRestantes->first()->getKey());
        $this->assertNull(HypotheseLigne::query()->find($premiereLigneId));
    }

    // -----------------------------------------------------------------
    // FIX-L6-08 — PREUVES HORS HTTP. Avant ce deplacement, l'enchainement
    // creation -> cascade et le controle de duree maximale vivaient dans
    // HypothesesController : seul un appel HTTP les exercait, et aucun test
    // ne verifiait qu'un appelant direct du service (commande, job, import)
    // en beneficiait aussi. Ces deux tests appellent AgregatJeuHypotheses
    // SANS PASSER PAR HTTP.
    // -----------------------------------------------------------------

    /**
     * ARB-L6-06 : « TOUT jeu possede une cascade des sa creation » doit etre
     * vrai pour TOUT appelant du service, pas seulement
     * HypothesesController::store().
     */
    public function test_creer_enregistre_la_cascade_sans_passer_par_http(): void
    {
        $jeu = $this->service->creer($this->entete(), $this->lignesValides(), $this->repartitionMensuelleValide(), []);

        $totalCascade = CascadeCalculee::query()
            ->where('jeu_id', $jeu->getKey())
            ->whereNull('ligne_offre_id')
            ->first();

        $this->assertNotNull($totalCascade, 'La cascade doit exister des la creation du jeu, meme sans passer par HTTP (ARB-L6-06).');
        $this->assertSame(
            2,
            CascadeCalculee::query()->where('jeu_id', $jeu->getKey())->whereNotNull('ligne_offre_id')->count(),
            'Une ligne de cascade par ligne d\'offre du jeu (deux lignes ici).'
        );
    }

    /**
     * ARB-L6-04 : le controle anticipe de la duree maximale de 24 mois doit
     * s'appliquer pour TOUT appelant du service, avant meme d'atteindre la
     * base — pas seulement lorsque la requete transite par
     * HypothesesController::store().
     */
    public function test_creer_refuse_une_periode_de_plus_de_24_mois_sans_passer_par_http(): void
    {
        $entete = $this->entete();
        $entete['date_debut'] = '2026-01-01';
        $entete['date_fin'] = '2028-06-30';

        try {
            $this->service->creer($entete, $this->lignesValides(), $this->repartitionMensuelleValide(), []);
            $this->fail('Une periode de plus de 24 mois aurait du etre refusee.');
        } catch (DonneeInvalideMetier $exception) {
            $this->assertSame('periode_trop_longue', $exception->codeMetier);
        }
    }

    /**
     * ARB-L6-06 AMENDE le 25/10/2026 (ECART-L6-01 ferme) : modifier() doit
     * recalculer la cascade, exactement comme creer() — sans quoi un
     * brouillon modifie (ici : ticket_moyen double) laisserait lire une
     * cascade perimee sur GET /pilotage/cascade jusqu'a l'activation.
     */
    public function test_modifier_un_brouillon_recalcule_la_cascade(): void
    {
        $jeu = $this->service->creer($this->entete(), $this->lignesValides(), $this->repartitionMensuelleValide(), []);

        $ligneCascadeAvant = CascadeCalculee::query()
            ->where('jeu_id', $jeu->getKey())
            ->where('ligne_offre_id', $this->ligneOffreA->getKey())
            ->first();

        $nouvellesLignes = [
            ['ligne_offre_id' => $this->ligneOffreA->getKey(), 'part' => '1.0000', 'ticket_moyen' => 50_000_000],
        ];

        $this->service->modifier($jeu, $this->entete(), $nouvellesLignes, $this->repartitionMensuelleValide(), []);

        $ligneCascadeApres = CascadeCalculee::query()
            ->where('jeu_id', $jeu->getKey())
            ->where('ligne_offre_id', $this->ligneOffreA->getKey())
            ->first();

        $this->assertNotNull($ligneCascadeAvant);
        $this->assertNotNull($ligneCascadeApres);
        $this->assertNotSame(
            $ligneCascadeAvant->affaires,
            $ligneCascadeApres->affaires,
            'Doubler le ticket moyen doit changer le nombre d\'affaires requises dans la cascade recalculee.'
        );
    }

    /**
     * ECART-L6-01 ferme le 25/10/2026 : modifier() doit subir le MEME
     * controle anticipe de duree maximale que creer() (ARB-L6-04) — un
     * PATCH peut deplacer les dates au meme titre qu'un POST.
     */
    public function test_modifier_refuse_une_periode_de_plus_de_24_mois(): void
    {
        $jeu = $this->service->creer($this->entete(), $this->lignesValides(), $this->repartitionMensuelleValide(), []);

        $entete = $this->entete();
        $entete['date_debut'] = '2026-01-01';
        $entete['date_fin'] = '2028-06-30';

        try {
            $this->service->modifier($jeu, $entete, $this->lignesValides(), $this->repartitionMensuelleValide(), []);
            $this->fail('Une periode de plus de 24 mois aurait du etre refusee.');
        } catch (DonneeInvalideMetier $exception) {
            $this->assertSame('periode_trop_longue', $exception->codeMetier);
        }
    }

    public function test_modifier_un_jeu_qui_nest_plus_brouillon_est_refuse(): void
    {
        $jeu = JeuHypotheses::factory()->enValidation()->create(['filiale_id' => $this->filiale->getKey()]);

        $this->expectException(ConflitDonnees::class);

        try {
            $this->service->modifier($jeu, $this->entete(), $this->lignesValides(), $this->repartitionMensuelleValide(), []);
        } catch (ConflitDonnees $exception) {
            $this->assertSame('jeu_fige', $exception->codeMetier);

            throw $exception;
        }
    }
}
