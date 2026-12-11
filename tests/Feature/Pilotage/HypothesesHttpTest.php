<?php

namespace Tests\Feature\Pilotage;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Groupe;
use Modules\Core\Models\ModuleFiliale;
use Modules\Core\Models\PerimetreSupervision;
use Modules\Core\Models\Utilisateur;
use Modules\Pilotage\Models\CascadeCalculee;
use Modules\Pilotage\Models\LigneOffre;
use Tests\Support\CreeLesRoles;
use Tests\TestCase;

/**
 * Mission BACKEND-L6c — couche HTTP du lot L6, module pilotage
 * (API-L6.json) : hypotheses, cascade, suivi de periode. Preuves exigees
 * par le rapport de livraison : la simulation NE PERSISTE RIEN (compte de
 * lignes avant/apres), 404 sur module inactif (jamais 403), validation
 * reservee au DG, cloisonnement par filiale, par_page plafonne a 100,
 * reproduction des cinq lignes de reference de la cascade, et
 * assertQueryCount identique a 3 et 24 mois sur cascade et suivi-periode.
 */
class HypothesesHttpTest extends TestCase
{
    use CreeLesRoles;
    use RefreshDatabase;

    private Groupe $groupe;

    private Filiale $filialeA;

    private Filiale $filialeB;

    protected function setUp(): void
    {
        parent::setUp();

        $this->creeLesRoles();

        $this->groupe = Groupe::factory()->create();
        $this->filialeA = Filiale::factory()->for($this->groupe)->create();
        $this->filialeB = Filiale::factory()->for($this->groupe)->create();

        $this->activerModulePilotage($this->filialeA);
        $this->activerModulePilotage($this->filialeB);
    }

    private function activerModulePilotage(Filiale $filiale): void
    {
        ModuleFiliale::query()->create(['filiale_id' => $filiale->getKey(), 'module' => 'pilotage', 'actif' => true]);
    }

    private function jeton(Utilisateur $utilisateur): string
    {
        return $utilisateur->createToken('api')->plainTextToken;
    }

    private function requeteAvec(Utilisateur $utilisateur, ?int $filialeContexte = null): static
    {
        Auth::forgetGuards();

        $requete = $this->withHeader('Authorization', 'Bearer '.$this->jeton($utilisateur));

        if ($filialeContexte !== null) {
            $requete = $requete->withHeader('X-Filiale-Id', (string) $filialeContexte);
        }

        return $requete;
    }

    private function creerLigneOffre(Filiale $filiale, string $libelle): LigneOffre
    {
        return LigneOffre::query()->create(['filiale_id' => $filiale->getKey(), 'libelle' => $libelle, 'actif' => true]);
    }

    /**
     * @return array<string, LigneOffre>
     */
    private function lignesOffreDeReference(Filiale $filiale): array
    {
        return [
            'etudes' => $this->creerLigneOffre($filiale, 'Etudes'),
            'conseil' => $this->creerLigneOffre($filiale, 'Conseil'),
            'formation' => $this->creerLigneOffre($filiale, 'Formation'),
            'facilitation' => $this->creerLigneOffre($filiale, 'Facilitation'),
        ];
    }

    /**
     * docs/tests.md § 1 — jeu de reference : objectif 400 000 000, closing
     * 0,25, rdv 3, piste->offre 0,50, quatre lignes d'offre. Periode de DEUX
     * mois pour rester simple (les valeurs de la cascade ne dependent QUE de
     * l'objectif, des taux et des lignes — jamais de la duree de la
     * periode).
     *
     * @param  array<string, LigneOffre>  $lignesOffre
     * @return array<string, mixed>
     */
    private function corpsJeuReference(array $lignesOffre, string $dateDebut = '2026-01-01', string $dateFin = '2026-02-28'): array
    {
        return [
            'libelle' => 'Objectifs reference',
            'date_debut' => $dateDebut,
            'date_fin' => $dateFin,
            'objectif_ca' => 400_000_000,
            'taux_closing' => '0.2500',
            'taux_piste_offre' => '0.5000',
            'rdv_moyens_par_offre' => '3.0',
            'lignes' => [
                ['ligne_offre_id' => $lignesOffre['etudes']->getKey(), 'part' => '0.3500', 'ticket_moyen' => 25_000_000],
                ['ligne_offre_id' => $lignesOffre['conseil']->getKey(), 'part' => '0.1000', 'ticket_moyen' => 15_000_000],
                ['ligne_offre_id' => $lignesOffre['formation']->getKey(), 'part' => '0.2000', 'ticket_moyen' => 10_000_000],
                ['ligne_offre_id' => $lignesOffre['facilitation']->getKey(), 'part' => '0.3500', 'ticket_moyen' => 40_000_000],
            ],
            'mensuel' => [
                ['mois' => '2026-01-01', 'poids' => '0.5000'],
                ['mois' => '2026-02-01', 'poids' => '0.5000'],
            ],
        ];
    }

    /**
     * Repartition mensuelle uniforme sur $n mois, algorithme impose
     * (EF-P6.3) : q = intdiv(10000, N), R = 10000 - q*N, les R premiers
     * mois recoivent q+1, les autres q.
     *
     * @return list<array{mois: string, poids: string}>
     */
    private function repartitionUniforme(string $dateDebut, int $nombreDeMois): array
    {
        $q = intdiv(10000, $nombreDeMois);
        $r = 10000 - $q * $nombreDeMois;
        $curseur = Carbon::parse($dateDebut)->startOfMonth();
        $mensuel = [];

        for ($i = 0; $i < $nombreDeMois; $i++) {
            $poidsE4 = $i < $r ? $q + 1 : $q;
            $mensuel[] = ['mois' => $curseur->toDateString(), 'poids' => sprintf('%d.%04d', intdiv($poidsE4, 10000), $poidsE4 % 10000)];
            $curseur = $curseur->copy()->addMonth();
        }

        return $mensuel;
    }

    // -----------------------------------------------------------------
    // Cas nominal des huit operations.
    // -----------------------------------------------------------------

    public function test_creation_dun_jeu_rend_lagregat_complet_en_statut_brouillon(): void
    {
        $lignesOffre = $this->lignesOffreDeReference($this->filialeA);
        $responsable = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $responsable->assignRole('responsable_commercial');

        $reponse = $this->requeteAvec($responsable)->postJson('/api/v1/pilotage/hypotheses', $this->corpsJeuReference($lignesOffre));

        $reponse->assertStatus(201);
        $reponse->assertJsonPath('statut', 'brouillon');
        $reponse->assertJsonPath('objectif_ca', 400_000_000);
        $reponse->assertJsonPath('taux_closing', '0.2500');
        $this->assertCount(4, $reponse->json('lignes'));
        $this->assertCount(2, $reponse->json('mensuel'));
        $this->assertSame([], $reponse->json('commerciaux'));
    }

    public function test_liste_des_jeux_dhypotheses(): void
    {
        $lignesOffre = $this->lignesOffreDeReference($this->filialeA);
        $responsable = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $responsable->assignRole('responsable_commercial');

        $this->requeteAvec($responsable)->postJson('/api/v1/pilotage/hypotheses', $this->corpsJeuReference($lignesOffre))->assertStatus(201);

        $reponse = $this->requeteAvec($responsable)->getJson('/api/v1/pilotage/hypotheses');

        $reponse->assertOk();
        $reponse->assertJsonPath('meta.total', 1);
        $this->assertArrayNotHasKey('lignes', $reponse->json('data.0'));
    }

    public function test_soumission_dun_brouillon_passe_en_validation(): void
    {
        [$responsable, $jeuId] = $this->creerJeuBrouillon();

        $reponse = $this->requeteAvec($responsable)->postJson("/api/v1/pilotage/hypotheses/{$jeuId}/soumettre", []);

        $reponse->assertOk();
        $reponse->assertJsonPath('statut', 'en_validation');
        $this->assertArrayNotHasKey('lignes', $reponse->json());
    }

    public function test_validation_par_le_dg_active_le_jeu(): void
    {
        [$responsable, $jeuId] = $this->creerJeuBrouillon();
        $this->requeteAvec($responsable)->postJson("/api/v1/pilotage/hypotheses/{$jeuId}/soumettre", [])->assertOk();

        $dg = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $dg->assignRole('dg_filiale');

        $reponse = $this->requeteAvec($dg)->postJson("/api/v1/pilotage/hypotheses/{$jeuId}/valider", ['decision' => 'approuve']);

        $reponse->assertOk();
        $reponse->assertJsonPath('statut', 'actif');
        $this->assertNotNull($reponse->json('valide_par'));
        $this->assertNotNull($reponse->json('valide_at'));
    }

    public function test_consultation_des_valeurs_observees(): void
    {
        [$responsable, $jeuId] = $this->creerJeuBrouillon();

        $reponse = $this->requeteAvec($responsable)->getJson("/api/v1/pilotage/hypotheses/{$jeuId}/observe");

        $reponse->assertOk();
        $reponse->assertJsonPath('mois_observes', 0);
        $reponse->assertJsonPath('taux_closing.source', 'indisponible');
        $this->assertNull($reponse->json('taux_closing.observe'));
        $this->assertNull($reponse->json('taux_closing.ecart_relatif'));
        $this->assertFalse($reponse->json('taux_closing.alerte'));
    }

    public function test_consultation_cascade_reproduit_les_cinq_lignes_de_reference(): void
    {
        [$responsable, $jeuId] = $this->creerJeuBrouillon();

        $reponse = $this->requeteAvec($responsable)->getJson('/api/v1/pilotage/cascade?jeu_id='.$jeuId);

        $reponse->assertOk();
        /** @var list<array<string, mixed>> $lignesJson */
        $lignesJson = $reponse->json('lignes');
        $lignes = collect($lignesJson)->keyBy(fn (array $l): string => (string) $l['ligne_offre']['libelle']);

        $this->assertSame(6, $lignes['Etudes']['affaires']);
        $this->assertSame(24, $lignes['Etudes']['offres']);
        $this->assertSame(3, $lignes['Conseil']['affaires']);
        $this->assertSame(12, $lignes['Conseil']['offres']);
        $this->assertSame(8, $lignes['Formation']['affaires']);
        $this->assertSame(32, $lignes['Formation']['offres']);
        $this->assertSame(4, $lignes['Facilitation']['affaires']);
        $this->assertSame(16, $lignes['Facilitation']['offres']);

        $reponse->assertJsonPath('total.affaires', 21);
        $reponse->assertJsonPath('total.offres', 84);
        $reponse->assertJsonPath('total.pipeline_requis', 1_740_000_000);
        $reponse->assertJsonPath('total.rdv_requis', 252);
        $reponse->assertJsonPath('total.pistes_requises', 168);
        $reponse->assertJsonPath('ecart_arrondi.ca_implicite', 435_000_000);
        $reponse->assertJsonPath('ecart_arrondi.ecart_absolu', 35_000_000);
        $reponse->assertJsonPath('ecart_arrondi.ecart_relatif', '0.0875');
    }

    public function test_consultation_du_suivi_de_periode(): void
    {
        [$responsable, $jeuId] = $this->creerJeuBrouillon();

        $reponse = $this->requeteAvec($responsable)->getJson('/api/v1/pilotage/suivi-periode?jeu_id='.$jeuId);

        $reponse->assertOk();
        $this->assertCount(2, $reponse->json('mois'));
        $this->assertNull($reponse->json('mois.0.realise'));
        $this->assertNull($reponse->json('mois.0.statut'));
        $this->assertNull($reponse->json('mois.0.calcule_at'));
        $reponse->assertJsonPath('cumul_realise.mois_instantanes', 0);
        $this->assertNull($reponse->json('statut_courant'));
    }

    // -----------------------------------------------------------------
    // EF-P7.9 — LA SIMULATION NE PERSISTE RIEN. Preuve par comptage.
    // -----------------------------------------------------------------

    public function test_la_simulation_de_cascade_ne_persiste_rien(): void
    {
        // Un jeu REEL existe deja (cascade_calculee porte donc DEJA des
        // lignes) : le comptage avant/apres n'est probant QUE si la table
        // n'est pas vide au depart. REUTILISE les lignes d'offre du jeu
        // deja cree (uq_ligne_offre_libelle interdit un second « Etudes »
        // dans la meme filiale).
        [$responsable] = $this->creerJeuBrouillon();
        $lignesOffre = LigneOffre::query()->where('filiale_id', $this->filialeA->getKey())->get()->keyBy(fn (LigneOffre $l): string => strtolower($l->libelle));

        $avant = CascadeCalculee::query()->count();

        $corps = [
            'objectif_ca' => 400_000_000,
            'taux_closing' => '0.2500',
            'taux_piste_offre' => '0.5000',
            'rdv_moyens_par_offre' => '3.0',
            'lignes' => [
                ['ligne_offre_id' => $lignesOffre['etudes']->getKey(), 'part' => '0.3500', 'ticket_moyen' => 25_000_000],
                ['ligne_offre_id' => $lignesOffre['conseil']->getKey(), 'part' => '0.1000', 'ticket_moyen' => 15_000_000],
                ['ligne_offre_id' => $lignesOffre['formation']->getKey(), 'part' => '0.2000', 'ticket_moyen' => 10_000_000],
                ['ligne_offre_id' => $lignesOffre['facilitation']->getKey(), 'part' => '0.3500', 'ticket_moyen' => 40_000_000],
            ],
        ];

        $reponse = $this->requeteAvec($responsable)->postJson('/api/v1/pilotage/cascade/simuler', $corps);

        $reponse->assertOk();
        $reponse->assertJsonPath('persiste', false);
        $reponse->assertJsonPath('total.affaires', 21);
        $reponse->assertJsonPath('total.offres', 84);
        $reponse->assertJsonPath('ecart_arrondi.ecart_relatif', '0.0875');

        $apres = CascadeCalculee::query()->count();

        fwrite(STDERR, "\n[EF-P7.9] pilotage_cascade_calculee -- avant simulation : {$avant} lignes -- apres simulation : {$apres} lignes\n");

        $this->assertSame($avant, $apres, 'POST /pilotage/cascade/simuler ne doit ecrire AUCUNE ligne dans pilotage_cascade_calculee (EF-P7.9).');
        $this->assertGreaterThan(0, $avant, 'Le comptage avant/apres n\'est probant que si la table portait deja des lignes.');
    }

    // -----------------------------------------------------------------
    // AMB-L6-02 resolue le 25/10/2026 : commentaire de decision,
    // facultatif sur approbation, obligatoire sur rejet.
    // -----------------------------------------------------------------

    public function test_rejet_sans_commentaire_est_refuse_en_422(): void
    {
        [$responsable, $jeuId] = $this->creerJeuBrouillon();
        $this->requeteAvec($responsable)->postJson("/api/v1/pilotage/hypotheses/{$jeuId}/soumettre", [])->assertOk();

        $dg = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $dg->assignRole('dg_filiale');

        $reponse = $this->requeteAvec($dg)->postJson("/api/v1/pilotage/hypotheses/{$jeuId}/valider", ['decision' => 'rejete']);

        $reponse->assertStatus(422);
        $reponse->assertJsonValidationErrors('commentaire');
    }

    public function test_rejet_avec_commentaire_le_conserve_et_repasse_en_brouillon(): void
    {
        [$responsable, $jeuId] = $this->creerJeuBrouillon();
        $this->requeteAvec($responsable)->postJson("/api/v1/pilotage/hypotheses/{$jeuId}/soumettre", [])->assertOk();

        $dg = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $dg->assignRole('dg_filiale');

        $reponse = $this->requeteAvec($dg)->postJson("/api/v1/pilotage/hypotheses/{$jeuId}/valider", [
            'decision' => 'rejete',
            'commentaire' => 'Le ticket moyen de la ligne Formation depasse de 26 % la valeur observee.',
        ]);

        $reponse->assertOk();
        $reponse->assertJsonPath('statut', 'brouillon');
        $reponse->assertJsonPath('commentaire', 'Le ticket moyen de la ligne Formation depasse de 26 % la valeur observee.');
    }

    public function test_approbation_sans_commentaire_reste_facultative(): void
    {
        [$responsable, $jeuId] = $this->creerJeuBrouillon();
        $this->requeteAvec($responsable)->postJson("/api/v1/pilotage/hypotheses/{$jeuId}/soumettre", [])->assertOk();

        $dg = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $dg->assignRole('dg_filiale');

        $reponse = $this->requeteAvec($dg)->postJson("/api/v1/pilotage/hypotheses/{$jeuId}/valider", ['decision' => 'approuve']);

        $reponse->assertOk();
        $this->assertNull($reponse->json('commentaire'));
    }

    public function test_approbation_avec_commentaire_le_conserve(): void
    {
        [$responsable, $jeuId] = $this->creerJeuBrouillon();
        $this->requeteAvec($responsable)->postJson("/api/v1/pilotage/hypotheses/{$jeuId}/soumettre", [])->assertOk();

        $dg = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $dg->assignRole('dg_filiale');

        $reponse = $this->requeteAvec($dg)->postJson("/api/v1/pilotage/hypotheses/{$jeuId}/valider", [
            'decision' => 'approuve',
            'commentaire' => 'OK pour activation. Revoir le ticket Formation en cours de periode.',
        ]);

        $reponse->assertOk();
        $reponse->assertJsonPath('commentaire', 'OK pour activation. Revoir le ticket Formation en cours de periode.');
    }

    public function test_champ_motif_inattendu_sur_validation_reste_un_422_de_forme(): void
    {
        [$responsable, $jeuId] = $this->creerJeuBrouillon();
        $this->requeteAvec($responsable)->postJson("/api/v1/pilotage/hypotheses/{$jeuId}/soumettre", [])->assertOk();

        $dg = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $dg->assignRole('dg_filiale');

        $reponse = $this->requeteAvec($dg)->postJson("/api/v1/pilotage/hypotheses/{$jeuId}/valider", [
            'decision' => 'approuve',
            'motif' => 'Un champ hors contrat.',
        ]);

        $reponse->assertStatus(422);
    }

    // -----------------------------------------------------------------
    // ECART-L6-01 ferme le 25/10/2026 : PATCH /pilotage/hypotheses/{id}.
    // -----------------------------------------------------------------

    public function test_modification_dun_brouillon_par_son_responsable_remplace_lagregat(): void
    {
        [$responsable, $jeuId] = $this->creerJeuBrouillon();

        $lignesOffre = LigneOffre::query()->where('filiale_id', $this->filialeA->getKey())->get()
            ->keyBy(fn (LigneOffre $l): string => strtolower($l->libelle))
            ->all();

        $corps = $this->corpsJeuReference($lignesOffre);
        $corps['libelle'] = 'Objectifs reference (corrige)';
        $corps['lignes'] = [
            ['ligne_offre_id' => $lignesOffre['etudes']->getKey(), 'part' => '1.0000', 'ticket_moyen' => 50_000_000],
        ];

        $reponse = $this->requeteAvec($responsable)->patchJson("/api/v1/pilotage/hypotheses/{$jeuId}", $corps);

        $reponse->assertOk();
        $reponse->assertJsonPath('libelle', 'Objectifs reference (corrige)');
        $this->assertCount(1, $reponse->json('lignes'));
    }

    public function test_modification_refusee_si_le_jeu_nest_plus_brouillon(): void
    {
        [$responsable, $jeuId] = $this->creerJeuBrouillon();
        $this->requeteAvec($responsable)->postJson("/api/v1/pilotage/hypotheses/{$jeuId}/soumettre", [])->assertOk();

        $lignesOffre = LigneOffre::query()->where('filiale_id', $this->filialeA->getKey())->get()
            ->keyBy(fn (LigneOffre $l): string => strtolower($l->libelle))
            ->all();

        $reponse = $this->requeteAvec($responsable)->patchJson(
            "/api/v1/pilotage/hypotheses/{$jeuId}",
            $this->corpsJeuReference($lignesOffre)
        );

        $reponse->assertStatus(409);
        $reponse->assertJsonPath('code', 'jeu_fige');
    }

    /**
     * Invariant 2 de l'entete du contrat (deja observe sur soumettre/valider/
     * observer) : un responsable d'une AUTRE filiale ne recoit pas 403 mais
     * 404 — le Global Scope de filiale exclut la ligne AVANT que la Policy
     * ne soit atteinte, exactement comme pour les trois autres chemins a
     * {id} de ce contrat.
     */
    public function test_modification_refusee_a_un_responsable_dune_autre_filiale(): void
    {
        [, $jeuId] = $this->creerJeuBrouillon();

        $lignesOffreB = $this->lignesOffreDeReference($this->filialeB);
        $responsableB = Utilisateur::factory()->create(['filiale_id' => $this->filialeB->getKey()]);
        $responsableB->assignRole('responsable_commercial');

        $reponse = $this->requeteAvec($responsableB)->patchJson(
            "/api/v1/pilotage/hypotheses/{$jeuId}",
            $this->corpsJeuReference($lignesOffreB)
        );

        $reponse->assertStatus(404);
        $this->assertNotSame(403, $reponse->status());
    }

    public function test_modification_refusee_a_un_commercial(): void
    {
        [, $jeuId] = $this->creerJeuBrouillon();

        $commercial = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $commercial->assignRole('commercial');

        $lignesOffre = LigneOffre::query()->where('filiale_id', $this->filialeA->getKey())->get()
            ->keyBy(fn (LigneOffre $l): string => strtolower($l->libelle))
            ->all();

        $reponse = $this->requeteAvec($commercial)->patchJson(
            "/api/v1/pilotage/hypotheses/{$jeuId}",
            $this->corpsJeuReference($lignesOffre)
        );

        $reponse->assertStatus(403);
    }

    // -----------------------------------------------------------------
    // ECART-L6-02 ferme le 26/10/2026 : POST /pilotage/hypotheses/{id}/reviser.
    // -----------------------------------------------------------------

    /**
     * @return array{0: Utilisateur, 1: int} responsable, id du jeu ACTIF
     */
    private function creerJeuActif(): array
    {
        [$responsable, $jeuId] = $this->creerJeuBrouillon();
        $this->requeteAvec($responsable)->postJson("/api/v1/pilotage/hypotheses/{$jeuId}/soumettre", [])->assertOk();

        $dg = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $dg->assignRole('dg_filiale');
        $this->requeteAvec($dg)->postJson("/api/v1/pilotage/hypotheses/{$jeuId}/valider", ['decision' => 'approuve'])->assertOk();

        return [$responsable, $jeuId];
    }

    public function test_revision_dun_jeu_actif_cree_un_brouillon_portant_revision_de_id(): void
    {
        [$responsable, $jeuId] = $this->creerJeuActif();

        $reponse = $this->requeteAvec($responsable)->postJson("/api/v1/pilotage/hypotheses/{$jeuId}/reviser", []);

        $reponse->assertStatus(201);
        $reponse->assertJsonPath('statut', 'brouillon');
        $reponse->assertJsonPath('revision_de_id', $jeuId);
        $this->assertNotSame($jeuId, $reponse->json('id'));
        $this->assertCount(4, $reponse->json('lignes'));

        // Le jeu source reste actif et consultable (EF-P6.6).
        $sourceJeu = $this->requeteAvec($responsable)->getJson('/api/v1/pilotage/hypotheses?detail=complet')
            ->collect('data')
            ->firstWhere('id', $jeuId);
        $this->assertSame('actif', $sourceJeu['statut']);
    }

    public function test_revision_accepte_un_libelle_personnalise(): void
    {
        [$responsable, $jeuId] = $this->creerJeuActif();

        $reponse = $this->requeteAvec($responsable)->postJson("/api/v1/pilotage/hypotheses/{$jeuId}/reviser", ['libelle' => 'Revision corrigee']);

        $reponse->assertStatus(201);
        $reponse->assertJsonPath('libelle', 'Revision corrigee');
    }

    public function test_revision_refusee_sur_un_jeu_qui_nest_pas_actif(): void
    {
        [$responsable, $jeuId] = $this->creerJeuBrouillon();

        $reponse = $this->requeteAvec($responsable)->postJson("/api/v1/pilotage/hypotheses/{$jeuId}/reviser", []);

        $reponse->assertStatus(409);
        $reponse->assertJsonPath('code', 'jeu_non_actif');
    }

    public function test_revision_refusee_a_un_commercial(): void
    {
        [, $jeuId] = $this->creerJeuActif();

        $commercial = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $commercial->assignRole('commercial');

        $reponse = $this->requeteAvec($commercial)->postJson("/api/v1/pilotage/hypotheses/{$jeuId}/reviser", []);

        $reponse->assertStatus(403);
    }

    public function test_revision_refusee_a_un_dg_filiale(): void
    {
        [, $jeuId] = $this->creerJeuActif();

        $dg = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $dg->assignRole('dg_filiale');

        $reponse = $this->requeteAvec($dg)->postJson("/api/v1/pilotage/hypotheses/{$jeuId}/reviser", []);

        $reponse->assertStatus(403);
    }

    public function test_revision_refusee_a_un_responsable_dune_autre_filiale(): void
    {
        [, $jeuId] = $this->creerJeuActif();

        $responsableB = Utilisateur::factory()->create(['filiale_id' => $this->filialeB->getKey()]);
        $responsableB->assignRole('responsable_commercial');

        $reponse = $this->requeteAvec($responsableB)->postJson("/api/v1/pilotage/hypotheses/{$jeuId}/reviser", []);

        $reponse->assertStatus(404);
        $this->assertNotSame(403, $reponse->status());
    }

    public function test_revision_refuse_un_champ_inattendu(): void
    {
        [$responsable, $jeuId] = $this->creerJeuActif();

        $reponse = $this->requeteAvec($responsable)->postJson("/api/v1/pilotage/hypotheses/{$jeuId}/reviser", ['objectif_ca' => 1]);

        $reponse->assertStatus(422);
    }

    // -----------------------------------------------------------------
    // Refus de droit par role — DG uniquement sur valider.
    // -----------------------------------------------------------

    public function test_validation_refusee_a_un_responsable_commercial(): void
    {
        [$responsable, $jeuId] = $this->creerJeuBrouillon();
        $this->requeteAvec($responsable)->postJson("/api/v1/pilotage/hypotheses/{$jeuId}/soumettre", [])->assertOk();

        $reponse = $this->requeteAvec($responsable)->postJson("/api/v1/pilotage/hypotheses/{$jeuId}/valider", ['decision' => 'approuve']);

        $reponse->assertStatus(403);
    }

    public function test_validation_refusee_a_un_commercial(): void
    {
        [$responsable, $jeuId] = $this->creerJeuBrouillon();
        $this->requeteAvec($responsable)->postJson("/api/v1/pilotage/hypotheses/{$jeuId}/soumettre", [])->assertOk();

        $commercial = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $commercial->assignRole('commercial');

        $reponse = $this->requeteAvec($commercial)->postJson("/api/v1/pilotage/hypotheses/{$jeuId}/valider", ['decision' => 'approuve']);

        $reponse->assertStatus(403);
    }

    public function test_creation_refusee_a_un_dg_filiale(): void
    {
        $lignesOffre = $this->lignesOffreDeReference($this->filialeA);
        $dg = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $dg->assignRole('dg_filiale');

        $reponse = $this->requeteAvec($dg)->postJson('/api/v1/pilotage/hypotheses', $this->corpsJeuReference($lignesOffre));

        $reponse->assertStatus(403);
    }

    /**
     * Invariant 2 d'API-L6 : un compte admin_groupe a un perimetre
     * commercial VIDE par construction — sur un chemin a {id}, le Global
     * Scope exclut la ligne AVANT que la Policy ne soit atteinte : 404, et
     * JAMAIS 403.
     */
    public function test_admin_groupe_recoit_404_et_non_403_sur_la_validation(): void
    {
        [$responsable, $jeuId] = $this->creerJeuBrouillon();
        $this->requeteAvec($responsable)->postJson("/api/v1/pilotage/hypotheses/{$jeuId}/soumettre", [])->assertOk();

        $admin = Utilisateur::factory()->compteGroupe()->create();
        $admin->assignRole('admin_groupe');

        $reponse = $this->requeteAvec($admin, $this->filialeA->getKey())->postJson("/api/v1/pilotage/hypotheses/{$jeuId}/valider", ['decision' => 'approuve']);

        $reponse->assertStatus(404);
        $this->assertNotSame(403, $reponse->status());
    }

    // -----------------------------------------------------------------
    // Cloisonnement par filiale.
    // -----------------------------------------------------------------

    public function test_cloisonnement_par_filiale_sur_la_liste_des_jeux(): void
    {
        $lignesOffreA = $this->lignesOffreDeReference($this->filialeA);
        $responsableA = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $responsableA->assignRole('responsable_commercial');
        $this->requeteAvec($responsableA)->postJson('/api/v1/pilotage/hypotheses', $this->corpsJeuReference($lignesOffreA))->assertStatus(201);

        $lignesOffreB = $this->lignesOffreDeReference($this->filialeB);
        $responsableB = Utilisateur::factory()->create(['filiale_id' => $this->filialeB->getKey()]);
        $responsableB->assignRole('responsable_commercial');
        $this->requeteAvec($responsableB)->postJson('/api/v1/pilotage/hypotheses', $this->corpsJeuReference($lignesOffreB))->assertStatus(201);

        $reponse = $this->requeteAvec($responsableA)->getJson('/api/v1/pilotage/hypotheses');

        $reponse->assertOk();
        $reponse->assertJsonPath('meta.total', 1);
    }

    // -----------------------------------------------------------------
    // 404 sur module pilotage inactif, JAMAIS 403.
    // -----------------------------------------------------------------

    public function test_module_pilotage_inactif_rend_404_jamais_403_sur_la_liste_des_hypotheses(): void
    {
        $filiale = Filiale::factory()->for($this->groupe)->create();
        $utilisateur = Utilisateur::factory()->create(['filiale_id' => $filiale->getKey()]);
        $utilisateur->assignRole('commercial');

        $reponse = $this->requeteAvec($utilisateur)->getJson('/api/v1/pilotage/hypotheses');

        $reponse->assertStatus(404);
        $this->assertNotSame(403, $reponse->status());
    }

    // -----------------------------------------------------------------
    // par_page plafonne a 100, RAMENE et jamais rejete.
    // -----------------------------------------------------------------

    public function test_par_page_est_plafonne_a_100_et_non_rejete(): void
    {
        $utilisateur = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $utilisateur->assignRole('commercial');

        $reponse = $this->requeteAvec($utilisateur)->getJson('/api/v1/pilotage/hypotheses?par_page=500');

        $reponse->assertOk();
        $reponse->assertJsonPath('meta.par_page', 100);
    }

    // -----------------------------------------------------------------
    // assertQueryCount — IDENTIQUE a 3 et 24 mois, sur cascade et
    // suivi-periode (ARCHI-L6 seuils_qualite, seuil corrige a 16).
    // -----------------------------------------------------------------

    public function test_nombre_de_requetes_de_la_cascade_identique_a_3_et_24_mois(): void
    {
        $requetes3Mois = $this->compterRequetesCascade(3);
        $requetes24Mois = $this->compterRequetesCascade(24);

        fwrite(STDERR, "\n[ARCHI-L6] GET /pilotage/cascade -- 3 mois : {$requetes3Mois} requetes -- 24 mois : {$requetes24Mois} requetes\n");

        $this->assertSame($requetes3Mois, $requetes24Mois, 'GET /pilotage/cascade doit emettre le MEME nombre de requetes quelle que soit la duree de la periode.');
        $this->assertLessThanOrEqual(16, $requetes3Mois);
    }

    public function test_nombre_de_requetes_du_suivi_de_periode_identique_a_3_et_24_mois(): void
    {
        $requetes3Mois = $this->compterRequetesSuiviPeriode(3);
        $requetes24Mois = $this->compterRequetesSuiviPeriode(24);

        fwrite(STDERR, "\n[ARCHI-L6] GET /pilotage/suivi-periode -- 3 mois : {$requetes3Mois} requetes -- 24 mois : {$requetes24Mois} requetes\n");

        $this->assertSame($requetes3Mois, $requetes24Mois, 'GET /pilotage/suivi-periode doit emettre le MEME nombre de requetes quelle que soit la duree de la periode.');
        $this->assertLessThanOrEqual(16, $requetes3Mois);
    }

    private function compterRequetesCascade(int $nombreDeMois): int
    {
        $filiale = Filiale::factory()->for($this->groupe)->create();
        $this->activerModulePilotage($filiale);
        $lignesOffre = $this->lignesOffreDeReference($filiale);
        $responsable = Utilisateur::factory()->create(['filiale_id' => $filiale->getKey()]);
        $responsable->assignRole('responsable_commercial');

        $corps = $this->corpsJeuReference($lignesOffre, '2026-01-01', Carbon::parse('2026-01-01')->addMonths($nombreDeMois - 1)->endOfMonth()->toDateString());
        $corps['mensuel'] = $this->repartitionUniforme('2026-01-01', $nombreDeMois);

        $jeuId = $this->requeteAvec($responsable)->postJson('/api/v1/pilotage/hypotheses', $corps)->assertStatus(201)->json('id');

        DB::flushQueryLog();
        DB::enableQueryLog();

        $this->requeteAvec($responsable)->getJson('/api/v1/pilotage/cascade?jeu_id='.$jeuId)->assertOk();

        $nombre = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $nombre;
    }

    private function compterRequetesSuiviPeriode(int $nombreDeMois): int
    {
        $filiale = Filiale::factory()->for($this->groupe)->create();
        $this->activerModulePilotage($filiale);
        $lignesOffre = $this->lignesOffreDeReference($filiale);
        $responsable = Utilisateur::factory()->create(['filiale_id' => $filiale->getKey()]);
        $responsable->assignRole('responsable_commercial');

        $corps = $this->corpsJeuReference($lignesOffre, '2026-01-01', Carbon::parse('2026-01-01')->addMonths($nombreDeMois - 1)->endOfMonth()->toDateString());
        $corps['mensuel'] = $this->repartitionUniforme('2026-01-01', $nombreDeMois);

        $jeuId = $this->requeteAvec($responsable)->postJson('/api/v1/pilotage/hypotheses', $corps)->assertStatus(201)->json('id');

        DB::flushQueryLog();
        DB::enableQueryLog();

        $this->requeteAvec($responsable)->getJson('/api/v1/pilotage/suivi-periode?jeu_id='.$jeuId)->assertOk();

        $nombre = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $nombre;
    }

    /**
     * dirigeant_groupe, X-Filiale-Id fourni. MESURE, PAS SUPPOSEE : UNE
     * SEULE lecture de core_perimetre_supervision.
     *
     * SEUIL DESORMAIS TENU SUR CE CHEMIN. seuils_qualite
     * .requetes_max_resolution_perimetre = 1 (ARCHI-L1, reconduit par
     * ARCHI-L3 a ARCHI-L6 avec une « RESERVE HONNETE » tant que BUG-L1-12
     * restait ouvert) n'est plus une cible : il est mesure a 1 ici.
     * BUG-L1-12 — « declare non negociable, mesure a 2 sur le chemin
     * X-Filiale-Id » — est CLOS sur ce chemin. Verifie par QA-L1-12
     * (iteration 1) : 1 en execution isolee comme dans la suite complete.
     *
     * CE TEST A CHANGE DE NATURE : il ne fige plus un ecart constate, il
     * GARDE la non-regression. S'il rend 2, la duplication est REVENUE et
     * BUG-L1-12 se rouvre — ne pas ajuster l'attendu, chercher la cause.
     *
     * MECANISME QUI L'A FERMEE, pour ne pas le rechercher : la duplication
     * venait de DEUX CACHES MEMOISES DISTINCTS lisant chacun la meme table.
     * Sur ce chemin, Modules\Core\Http\Middleware\ContexteFiliale appelle
     * filialesAutorisees() (via VerifiePerimetre::dansLePerimetre) pour
     * verifier l'appartenance au perimetre AVANT de retrecir, puis
     * Utilisateur::restreindreFilialesAutoriseesA() appelle
     * perimetreDeSupervision() — deux caches froids, donc deux SELECT.
     * La mission L7c (ARCHI-L7-ADDENDUM, ADR-L7-11 decision (7)) a fait
     * appeler perimetreDeSupervision() par la branche 'dirigeant_groupe' de
     * Utilisateur::filialesAutorisees() au lieu d'y relire la table :
     * changement AU NIVEAU DU MODELE, donc global, et non limite aux deux
     * routes de consolidation qu'il visait. Le premier des deux appels
     * chauffe desormais le cache de l'autre. REGRESSION A SURVEILLER :
     * toute reintroduction d'une lecture directe de PerimetreSupervision
     * dans filialesAutorisees() (ou dans tout appelant place avant le
     * retrecissement) ramene le compte a 2.
     */
    public function test_lectures_de_perimetre_supervision_sur_le_suivi_de_periode_tenues_a_une(): void
    {
        [$responsable, $jeuId] = $this->creerJeuBrouillon();

        $admin = Utilisateur::factory()->compteGroupe()->create();
        $admin->assignRole('admin_groupe');
        $dirigeant = Utilisateur::factory()->compteGroupe()->create();
        $dirigeant->assignRole('dirigeant_groupe');

        PerimetreSupervision::query()->create([
            'utilisateur_id' => $dirigeant->getKey(),
            'filiale_id' => $this->filialeA->getKey(),
            'attribue_par' => $admin->getKey(),
            'attribue_at' => now(),
        ]);

        DB::flushQueryLog();
        DB::enableQueryLog();

        $this->requeteAvec($dirigeant, $this->filialeA->getKey())->getJson('/api/v1/pilotage/suivi-periode?jeu_id='.$jeuId)->assertOk();

        $lectures = collect(DB::getQueryLog())->filter(fn (array $q) => str_contains($q['query'], 'perimetre_supervision'))->count();

        DB::disableQueryLog();

        $this->assertSame(1, $lectures, 'GARDE-FOU DE NON-REGRESSION (BUG-L1-12, clos). seuils_qualite.requetes_max_resolution_perimetre = 1 est TENU sur le chemin X-Filiale-Id : core_perimetre_supervision doit etre lue EXACTEMENT UNE FOIS par requete HTTP. Si ce test rend 2, la duplication est revenue : la branche dirigeant_groupe de Utilisateur::filialesAutorisees() relit la table au lieu de deleguer a perimetreDeSupervision() (ARCHI-L7-ADDENDUM, ADR-L7-11 decision (7)) — ContexteFiliale resout alors le perimetre deux fois, une fois pour verifier l appartenance, une fois pour retrecir. Corriger la cause, jamais l attendu.');
    }

    /**
     * @return array{0: Utilisateur, 1: int}
     */
    private function creerJeuBrouillon(): array
    {
        $lignesOffre = $this->lignesOffreDeReference($this->filialeA);
        $responsable = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $responsable->assignRole('responsable_commercial');

        $jeuId = $this->requeteAvec($responsable)
            ->postJson('/api/v1/pilotage/hypotheses', $this->corpsJeuReference($lignesOffre))
            ->assertStatus(201)
            ->json('id');

        return [$responsable, $jeuId];
    }
}
