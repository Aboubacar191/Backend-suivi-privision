<?php

namespace Tests\Feature\Pilotage\Listeners;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Modules\Core\Events\ActiviteEnregistree;
use Modules\Core\Events\DevisAccepte;
use Modules\Core\Events\DevisEmis;
use Modules\Core\Events\PisteAbandonnee;
use Modules\Core\Events\PistePerdue;
use Modules\Core\Events\PisteQualifiee;
use Modules\Core\Events\SpectreMisAJour;
use Modules\Core\Models\Devis;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Groupe;
use Modules\Core\Models\ModuleFiliale;
use Modules\Core\Models\MotifPerte;
use Modules\Core\Models\Piste;
use Modules\Core\Models\Tiers;
use Modules\Core\Models\TypeActivite;
use Modules\Core\Models\Utilisateur;
use Modules\Core\Services\ActivationModule;
use Modules\Core\Services\EmissionDevis;
use Modules\Core\Services\EnregistrementActivite;
use Modules\Core\Services\PublicationEvenement;
use Modules\Core\Services\ReponseDevis;
use Modules\Core\Services\TransitionStatutPiste;
use RuntimeException;
use Tests\TestCase;

/**
 * ADR-L5-05, docs/architecture.md ligne 44 — LA PREUVE CENTRALE DE LA
 * MISSION : « un ecouteur qui echoue ne bloque JAMAIS l'action d'origine ».
 * La garantie vient de la file (QUEUE_CONNECTION=sync en test : l'ecouteur
 * s'execute ICI, synchrone, dans le meme appel que
 * Core\Services\PublicationEvenement::publier()) et du try/catch UNIQUE de
 * PublicationEvenement — jamais d'un try/catch de confort pose dans un
 * ecouteur de pilotage (interdit par ADR-L5-05).
 *
 * Chaque test force le PREMIER collaborateur reellement invoque par
 * l'ecouteur reel (Core\Services\ActivationModule::estActif) a lever, pour
 * chacun des six ecouteurs, puis verifie que l'ACTION D'ORIGINE (la piste
 * qualifiee, l'activite enregistree, le devis emis, la reponse au devis, la
 * piste perdue) ABOUTIT malgre tout.
 */
class EcouteursNonBloquantsTest extends TestCase
{
    use RefreshDatabase;

    private Filiale $filiale;

    private Tiers $tiers;

    private Utilisateur $utilisateur;

    protected function setUp(): void
    {
        parent::setUp();

        $groupe = Groupe::factory()->create();
        $this->filiale = Filiale::factory()->for($groupe)->create();
        $this->tiers = Tiers::factory()->create(['filiale_id' => $this->filiale->getKey()]);
        $this->utilisateur = Utilisateur::factory()->create(['filiale_id' => $this->filiale->getKey()]);

        ModuleFiliale::query()->create(['filiale_id' => $this->filiale->getKey(), 'module' => 'pilotage', 'actif' => true]);

        // Les six ecouteurs de pilotage partagent Core\Services\ActivationModule
        // comme PREMIERE instruction (ADR-L5-05). Le lier a une panne simulee
        // fait lever CHACUN d'eux des la premiere ligne de son handle().
        // Ne leve QUE pour 'pilotage' : Suivi\Observers\CopieSpectreAlaCreationDePiste
        // (ADR-L3-04) interroge le MEME service pour 'suivi', de facon
        // SYNCHRONE, a la creation de toute Piste — le faire lever
        // inconditionnellement casserait la creation des pistes de ce test,
        // qui n'a rien a voir avec l'ecouteur mis en cause.
        $this->app->bind(ActivationModule::class, fn () => new class extends ActivationModule
        {
            public function __construct() {}

            public function estActif(int $filialeId, string $module): bool
            {
                if ($module === 'pilotage') {
                    throw new RuntimeException('Panne simulee de pilotage (L5) — ne doit JAMAIS atteindre le CRM.');
                }

                return false;
            }
        });
    }

    public function test_ouvrirentreepipeline_en_echec_ne_bloque_pas_la_qualification_de_la_piste(): void
    {
        $this->attendreCritique(PisteQualifiee::class);

        $piste = Piste::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'tiers_id' => $this->tiers->getKey(),
            'porteur_id' => $this->utilisateur->getKey(),
            'statut' => 'qualification',
        ]);

        $piste = app(TransitionStatutPiste::class)->qualifier($piste, $this->utilisateur);

        $this->assertSame('en_cours', $piste->statut, "L'action d'origine doit ABOUTIR malgre l'echec de l'ecouteur.");
        $this->assertDatabaseHas('core.piste', ['id' => $piste->getKey(), 'statut' => 'en_cours']);
    }

    public function test_evaluerrdvqualifie_en_echec_ne_bloque_pas_lenregistrement_de_lactivite(): void
    {
        $this->attendreCritique(ActiviteEnregistree::class);

        $type = TypeActivite::factory()->create(['filiale_id' => $this->filiale->getKey(), 'compte_rdv' => true]);
        $piste = Piste::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'tiers_id' => $this->tiers->getKey(),
            'porteur_id' => $this->utilisateur->getKey(),
            'statut' => 'en_cours',
        ]);

        $activite = app(EnregistrementActivite::class)->enregistrer([
            'piste_id' => $piste->getKey(),
            'tiers_id' => $this->tiers->getKey(),
            'type_activite_id' => $type->getKey(),
            'date_heure' => now()->subHour(),
            'objet' => 'RDV de qualification',
        ], $this->filiale->getKey(), $this->utilisateur);

        $this->assertNotNull($activite->getKey(), "L'action d'origine doit ABOUTIR malgre l'echec de l'ecouteur.");
        $this->assertDatabaseHas('core.activite', ['id' => $activite->getKey()]);
    }

    public function test_majvaleurpiste_en_echec_ne_bloque_pas_lemission_du_devis(): void
    {
        $this->attendreCritique(DevisEmis::class);

        $piste = Piste::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'tiers_id' => $this->tiers->getKey(),
            'porteur_id' => $this->utilisateur->getKey(),
            'statut' => 'en_cours',
        ]);
        $devis = Devis::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'piste_id' => $piste->getKey(),
            'statut' => 'brouillon',
            'total_ht' => 1_500_000,
            'devise' => 'XOF',
        ]);

        $devis = app(EmissionDevis::class)->emettre($devis, $this->utilisateur);

        $this->assertSame('emis', $devis->statut, "L'action d'origine doit ABOUTIR malgre l'echec de l'ecouteur.");
        $this->assertDatabaseHas('core.devis', ['id' => $devis->getKey(), 'statut' => 'emis']);
    }

    public function test_enregistrercasigne_en_echec_ne_bloque_pas_la_reponse_au_devis(): void
    {
        $this->attendreCritique(DevisAccepte::class);

        $piste = Piste::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'tiers_id' => $this->tiers->getKey(),
            'porteur_id' => $this->utilisateur->getKey(),
            'statut' => 'negociation',
        ]);
        $devis = Devis::factory()->emis()->create([
            'filiale_id' => $this->filiale->getKey(),
            'piste_id' => $piste->getKey(),
        ]);

        $devis = app(ReponseDevis::class)->repondre($devis, 'accepte', $this->utilisateur, '2026-03-15');

        $this->assertSame('accepte', $devis->statut, "L'action d'origine doit ABOUTIR malgre l'echec de l'ecouteur.");
        $this->assertDatabaseHas('core.devis', ['id' => $devis->getKey(), 'statut' => 'accepte']);
    }

    public function test_sortirdupipeline_en_echec_ne_bloque_pas_la_perte_de_la_piste(): void
    {
        $this->attendreCritique(PistePerdue::class);

        $motif = MotifPerte::factory()->create(['filiale_id' => $this->filiale->getKey()]);
        $piste = Piste::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'tiers_id' => $this->tiers->getKey(),
            'porteur_id' => $this->utilisateur->getKey(),
            'statut' => 'en_cours',
        ]);

        $piste = app(TransitionStatutPiste::class)->marquerPerdue($piste, $motif->getKey(), $this->utilisateur);

        $this->assertSame('perdue', $piste->statut, "L'action d'origine doit ABOUTIR malgre l'echec de l'ecouteur.");
        $this->assertDatabaseHas('core.piste', ['id' => $piste->getKey(), 'statut' => 'perdue']);
    }

    /**
     * PisteAbandonnee partage le MEME ecouteur (SortirDuPipeline, enregistre
     * sur l'interface SortieDePiste) : preuve reprise pour la seconde
     * classe d'evenement couverte par ce meme ecouteur.
     */
    public function test_sortirdupipeline_en_echec_ne_bloque_pas_labandon_de_la_piste(): void
    {
        $this->attendreCritique(PisteAbandonnee::class);

        $motif = MotifPerte::factory()->create(['filiale_id' => $this->filiale->getKey()]);
        $piste = Piste::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'tiers_id' => $this->tiers->getKey(),
            'porteur_id' => $this->utilisateur->getKey(),
            'statut' => 'en_cours',
        ]);

        $piste = app(TransitionStatutPiste::class)->marquerAbandonnee($piste, $motif->getKey(), $this->utilisateur);

        $this->assertSame('abandonnee', $piste->statut, "L'action d'origine doit ABOUTIR malgre l'echec de l'ecouteur.");
    }

    /**
     * SpectreMisAJour n'est EMIS PAR AUCUN service de core (il est declare
     * dans core, EMIS PAR suivi, hors perimetre de cette mission — voir le
     * docblock de Modules\Core\Events\SpectreMisAJour). L'« action
     * d'origine » ici est l'appel a Core\Services\PublicationEvenement
     * lui-meme : le SEUL point d'emission d'evenement du projet, dont c'est
     * precisement la responsabilite d'absorber l'echec d'un ecouteur.
     */
    public function test_majcriterespectre_en_echec_ne_bloque_pas_la_publication_de_levenement(): void
    {
        $this->attendreCritique(SpectreMisAJour::class);

        $piste = Piste::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'tiers_id' => $this->tiers->getKey(),
            'porteur_id' => $this->utilisateur->getKey(),
            'statut' => 'en_cours',
        ]);

        app(PublicationEvenement::class)->publier(new SpectreMisAJour(
            pisteId: $piste->getKey(),
            filialeId: $this->filiale->getKey(),
            couverture: '0.7100',
            calculeLe: now()->toISOString(),
            declencheurUtilisateurId: $this->utilisateur->getKey(),
        ));

        // Si publier() n'avait pas absorbe l'echec de l'ecouteur, l'exception
        // aurait deja fait echouer ce test avant d'atteindre cette ligne :
        // la piste, elle, reste intacte, preuve que l'appelant n'a rien
        // perdu de l'action d'origine.
        $this->assertDatabaseHas('core.piste', ['id' => $piste->getKey(), 'statut' => 'en_cours']);
    }

    private function attendreCritique(string $classeEvenement): void
    {
        Log::shouldReceive('critical')
            ->once()
            ->withArgs(fn (string $message, array $contexte): bool => str_contains($message, 'publication_evenement')
                && $contexte['evenement'] === $classeEvenement);
    }
}
