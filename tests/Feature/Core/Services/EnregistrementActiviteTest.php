<?php

namespace Tests\Feature\Core\Services;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Modules\Core\Events\ActiviteEnregistree;
use Modules\Core\Exceptions\DonneeInvalideMetier;
use Modules\Core\Exceptions\RefusMetier;
use Modules\Core\Models\Activite;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Groupe;
use Modules\Core\Models\Tiers;
use Modules\Core\Models\TypeActivite;
use Modules\Core\Models\Utilisateur;
use Modules\Core\Services\EnregistrementActivite;
use Tests\TestCase;

/**
 * ARCHI-L2 § modele_donnees « core.activite » — RG-10. CA-34, CA-38.
 */
class EnregistrementActiviteTest extends TestCase
{
    use RefreshDatabase;

    private Filiale $filiale;

    private Tiers $tiers;

    private TypeActivite $type;

    private Utilisateur $auteur;

    protected function setUp(): void
    {
        parent::setUp();

        $groupe = Groupe::factory()->create();
        $this->filiale = Filiale::factory()->for($groupe)->create();
        $this->tiers = Tiers::factory()->create(['filiale_id' => $this->filiale->getKey()]);
        $this->type = TypeActivite::factory()->for($this->filiale, 'filiale')->create();
        $this->auteur = Utilisateur::factory()->create(['filiale_id' => $this->filiale->getKey()]);
    }

    /**
     * @param  array<string, mixed>  $override
     * @return array<string, mixed>
     */
    private function donnees(array $override = []): array
    {
        return array_merge([
            'tiers_id' => $this->tiers->getKey(),
            'type_activite_id' => $this->type->getKey(),
            'date_heure' => now()->subHour(),
            'objet' => 'Appel de decouverte',
        ], $override);
    }

    /**
     * CA-34 — une date future est un 422.
     */
    public function test_une_date_future_est_refusee_en_422(): void
    {
        try {
            app(EnregistrementActivite::class)->enregistrer(
                $this->donnees(['date_heure' => now()->addDay()]),
                $this->filiale->getKey(),
                $this->auteur,
            );
            $this->fail('DonneeInvalideMetier attendue.');
        } catch (DonneeInvalideMetier $exception) {
            $this->assertSame('date_activite_future', $exception->codeMetier);
        }
    }

    public function test_une_date_passee_est_acceptee_et_publie_activiteenregistree(): void
    {
        Event::fake([ActiviteEnregistree::class]);

        $activite = app(EnregistrementActivite::class)->enregistrer($this->donnees(), $this->filiale->getKey(), $this->auteur);

        $this->assertNotNull($activite->getKey());
        Event::assertDispatched(ActiviteEnregistree::class, fn (ActiviteEnregistree $e): bool => $e->activiteId === $activite->getKey()
            && $e->tiersId === $this->tiers->getKey()
            && $e->typeActiviteId === $this->type->getKey());
    }

    /**
     * CA-34 — modification libre PENDANT le delai parametre (defaut 48h,
     * repli documente).
     */
    public function test_modification_directe_reussit_dans_le_delai(): void
    {
        $activite = Activite::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'tiers_id' => $this->tiers->getKey(),
            'type_activite_id' => $this->type->getKey(),
            'auteur_id' => $this->auteur->getKey(),
            'date_heure' => now()->subHours(2),
        ]);

        app(EnregistrementActivite::class)->modifier($activite, ['objet' => 'Objet corrige'], $this->auteur);

        $activite->refresh();
        $this->assertSame('Objet corrige', $activite->objet);
    }

    /**
     * CA-34 — au-dela du delai, la modification directe est refusee (403)
     * au profit d'un correctif trace.
     */
    public function test_modification_directe_est_refusee_hors_delai(): void
    {
        $activite = Activite::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'tiers_id' => $this->tiers->getKey(),
            'type_activite_id' => $this->type->getKey(),
            'auteur_id' => $this->auteur->getKey(),
            'date_heure' => now()->subDays(3),
        ]);

        // created_at est renseigne par Eloquent a la creation : on le
        // recule explicitement pour placer l'activite HORS du delai de
        // 48h par defaut (Repli\ParametresFilialeParDefaut), sans quoi le
        // test dependrait du temps ecoule pendant son execution.
        Activite::query()->where('id', $activite->getKey())->update(['created_at' => now()->subHours(72)]);
        $activite->refresh();

        try {
            app(EnregistrementActivite::class)->modifier($activite, ['objet' => 'Tentative interdite'], $this->auteur);
            $this->fail('RefusMetier attendue.');
        } catch (RefusMetier $exception) {
            $this->assertSame('activite_hors_delai_modification', $exception->codeMetier);
        }

        $activite->refresh();
        $this->assertNotSame('Tentative interdite', $activite->objet);
    }

    /**
     * RG-10, RG-22 — le correctif est une NOUVELLE ligne, l'originale n'est
     * jamais ecrasee, et un correctif publie ActiviteEnregistree (vaut
     * enregistrement).
     */
    public function test_corriger_cree_une_nouvelle_ligne_sans_toucher_loriginale(): void
    {
        Event::fake([ActiviteEnregistree::class]);

        $originale = Activite::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'tiers_id' => $this->tiers->getKey(),
            'type_activite_id' => $this->type->getKey(),
            'auteur_id' => $this->auteur->getKey(),
            'date_heure' => now()->subDays(3),
            'objet' => 'Objet original',
        ]);
        Activite::query()->where('id', $originale->getKey())->update(['created_at' => now()->subHours(72)]);

        $correctif = app(EnregistrementActivite::class)->corriger($originale, ['objet' => 'Objet corrige par correctif'], $this->auteur);

        $originale->refresh();
        $this->assertSame('Objet original', $originale->objet, 'La ligne originale ne doit JAMAIS etre ecrasee.');
        $this->assertSame('Objet corrige par correctif', $correctif->objet);
        $this->assertSame($originale->getKey(), $correctif->correctif_de_id);
        $this->assertSame(2, Activite::query()->where('tiers_id', $this->tiers->getKey())->count());

        Event::assertDispatched(ActiviteEnregistree::class, fn (ActiviteEnregistree $e): bool => $e->activiteId === $correctif->getKey());
    }

    public function test_un_correctif_avec_date_future_est_egalement_refuse(): void
    {
        $originale = Activite::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'tiers_id' => $this->tiers->getKey(),
            'type_activite_id' => $this->type->getKey(),
            'auteur_id' => $this->auteur->getKey(),
        ]);

        $this->expectException(DonneeInvalideMetier::class);

        app(EnregistrementActivite::class)->corriger($originale, ['date_heure' => now()->addDay()], $this->auteur);
    }

    /**
     * CA-38 (RGL2-01) — LA PREUVE CENTRALE : un ecouteur qui leve une
     * exception NE BLOQUE JAMAIS l'action d'origine. Enregistre un
     * ecouteur ShouldQueue qui leve systematiquement sur ActiviteEnregistree,
     * verifie que l'activite est neanmoins persistee (l'action metier
     * ABOUTIT) et que l'echec est journalise en CRITICAL par
     * Core\Services\PublicationEvenement — jamais remonte a l'appelant.
     */
    public function test_un_ecouteur_en_echec_ne_bloque_jamais_lenregistrement_de_lactivite(): void
    {
        Log::shouldReceive('critical')
            ->once()
            ->withArgs(fn (string $message, array $contexte): bool => str_contains($message, 'publication_evenement')
                && $contexte['evenement'] === ActiviteEnregistree::class);

        $ecouteurEnEchec = new class implements ShouldQueue
        {
            public static bool $appele = false;

            public function handle(ActiviteEnregistree $evenement): void
            {
                self::$appele = true;

                throw new \RuntimeException('Panne simulee de pilotage (L5) — ne doit JAMAIS atteindre le CRM.');
            }
        };

        $this->assertInstanceOf(ShouldQueue::class, $ecouteurEnEchec, 'ADR-L2-01 couche 1 : tout ecouteur est un job.');

        Event::listen(ActiviteEnregistree::class, $ecouteurEnEchec->handle(...));

        // QUEUE_CONNECTION=sync en test (phpunit.xml) : l'ecouteur s'execute
        // ICI, synchrone, dans le meme appel que publier(). S'il n'etait
        // pas absorbe par PublicationEvenement, l'exception remonterait et
        // AUCUNE activite ne serait retournee par ce test.
        $activite = app(EnregistrementActivite::class)->enregistrer($this->donnees(), $this->filiale->getKey(), $this->auteur);

        $this->assertNotNull($activite->getKey(), "L'action d'origine doit ABOUTIR malgre l'echec de l'ecouteur.");
        $this->assertDatabaseHas('core.activite', ['id' => $activite->getKey()]);
        $this->assertTrue($ecouteurEnEchec::$appele, "L'ecouteur doit avoir ete effectivement invoque (preuve qu'il a bien ete atteint puis absorbe).");
    }
}
