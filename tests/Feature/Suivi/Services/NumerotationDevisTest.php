<?php

namespace Tests\Feature\Suivi\Services;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Modules\Core\Exceptions\ConflitDonnees;
use Modules\Core\Models\Devis;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Groupe;
use Modules\Core\Models\Piste;
use Modules\Core\Models\Tiers;
use Modules\Core\Models\Utilisateur;
use Modules\Suivi\Services\NumerotationDevis;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * ARCHI-L4 § ADR-L4-02 — RG-32 : numerotation sequentielle par filiale et
 * par annee, SANS TROU, attribuee A LA VALIDATION. docs/tests.md ligne 52 :
 * « Numerotation : sequence sans trou sous 50 validations concurrentes » —
 * exigence de test OPPOSABLE, prouvee ici sous CONCURRENCE REELLE (50
 * processus PHP OS distincts, chacun sa propre connexion PostgreSQL — voir
 * tests/Support/scripts/allouer-numero-devis.php), pas une simulation
 * sequentielle dans le processus de test.
 */
class NumerotationDevisTest extends TestCase
{
    use RefreshDatabase;

    /**
     * QA-L6-DIAG (23/09/2026) — plafond EXPLICITE du temps de vie d'un des 50
     * processus concurrents. Avant cette constante, aucune valeur n'etait
     * choisie : Symfony\Component\Process\Process applique alors son defaut
     * IMPLICITE de 60 s, que personne n'avait mesure — et une execution de
     * l'ouverture de L6 est morte dessus
     * (« exceeded the timeout of 60 seconds »).
     *
     * MESURE, poste a 4 coeurs, machine au repos, base isolee
     * (tests/base-de-test-isolee.sh, --filter=NumerotationDevis) :
     *   - un processus SEUL (demarrage Laravel + une requete) : 0,68 a 0,83 s ;
     *   - les 50 processus CONCURRENTS : phase totale 36,8 s, processus le
     *     plus lent 34,8 s, median 29,0 s.
     * Le cout n'est donc PAS le demarrage (0,8 s x 50 / 4 coeurs = 10 s
     * incompressibles) mais la CONTENTION : 50 processus sur 4 coeurs, plus la
     * section critique serialisee par SELECT ... FOR UPDATE. Le nombre de
     * migrations du depot n'y entre pour rien : allouer-numero-devis.php ne
     * migre pas, il bootstrape et alloue.
     *
     * 34,8 s mesures contre 60 s de defaut : il ne restait que 1,7x de marge,
     * qu'une machine occupee consomme sans qu'aucune regression de code n'ait
     * eu lieu. 180 s = 5,2x le pire cas mesure. Ce plafond ne relache AUCUNE
     * assertion (50 processus, zero trou, zero doublon, compteur exact sont
     * inchanges) : il distingue seulement une machine lente d'un protocole
     * bloque. La ligne [RG-32 MESURE] ci-dessous rend l'erosion de cette marge
     * VISIBLE a chaque execution, au lieu de la laisser surgir en panne.
     */
    private const PLAFOND_PAR_PROCESSUS_SECONDES = 180;

    /**
     * SANS CETTE LIGNE, RefreshDatabase enveloppe CHAQUE test dans une
     * transaction non commise et la ROLLBACK en tearDown (BEGIN ... jamais
     * COMMIT) : les fixtures crees pendant le test seraient INVISIBLES a
     * toute AUTRE connexion PostgreSQL, exactement le cas de
     * test_cinquante_validations_concurrentes_sans_trou, qui a besoin que
     * 50 PROCESSUS PHP DISTINCTS (donc 50 connexions distinctes) lisent les
     * devis crees par le processus de test. Le vide desactive UNIQUEMENT
     * l'enveloppe transactionnelle : la migration reste geree par
     * RefreshDatabase (migrate:fresh, une fois par lancement). Le nettoyage
     * repose sur le prochain migrate:fresh du lancement suivant — la suite
     * ne s'execute qu'a travers tests/base-de-test-isolee.sh, sur une base
     * jetable, jamais sur crm_pilocom (regle du projet).
     */
    /** @var array<int, string> */
    protected $connectionsToTransact = [];

    private Filiale $filiale;

    private Utilisateur $auteur;

    protected function setUp(): void
    {
        parent::setUp();

        $groupe = Groupe::factory()->create();
        $this->filiale = Filiale::factory()->for($groupe)->create();
        $this->auteur = Utilisateur::factory()->create(['filiale_id' => $this->filiale->getKey()]);
    }

    protected function tearDown(): void
    {
        DB::statement('SET FOREIGN_KEY_CHECKS=0');
        foreach (['core_compteur_devis', 'core_devis', 'core_piste', 'core_tiers', 'core_utilisateur', 'core_filiale', 'core_groupe'] as $table) {
            DB::table($table)->delete();
        }
        DB::statement('SET FOREIGN_KEY_CHECKS=1');

        parent::tearDown();
    }

    public function test_attribuer_numerote_un_devis_valide_et_le_fait_passer_au_statut_valide(): void
    {
        $devis = $this->creerDevisBrouillon();

        $numero = (new NumerotationDevis)->attribuer($devis);

        $this->assertMatchesRegularExpression('/^'.preg_quote($this->filiale->code, '/').'-DEV-\d{4}-\d{4}$/', $numero);
        $devis->refresh();
        $this->assertSame($numero, $devis->numero);
        $this->assertSame('valide', $devis->statut);
    }

    public function test_devis_deja_numerote_leve_a_letape_1_rejeu_inoffensif(): void
    {
        $devis = $this->creerDevisBrouillon();
        $premier = (new NumerotationDevis)->attribuer($devis);
        $devis->refresh();

        try {
            (new NumerotationDevis)->attribuer($devis);
            $this->fail('ConflitDonnees attendue (devis_deja_numerote).');
        } catch (ConflitDonnees $exception) {
            $this->assertSame('devis_deja_numerote', $exception->codeMetier);
        }

        $devis->refresh();
        $this->assertSame($premier, $devis->numero, 'Le rejeu ne consomme jamais un second numero.');
    }

    public function test_une_version_herite_du_numero_de_la_racine_sans_consommer_de_rang(): void
    {
        $racine = $this->creerDevisBrouillon();
        (new NumerotationDevis)->attribuer($racine);
        $racine->refresh();

        $version = Devis::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'piste_id' => $racine->piste_id,
            'parent_id' => $racine->getKey(),
            'version' => 2,
            'statut' => 'brouillon',
            'created_by' => $this->auteur->getKey(),
        ]);

        $numeroVersion = (new NumerotationDevis)->attribuer($version);

        $this->assertSame("{$racine->numero}-V2", $numeroVersion);

        // La version n'a consomme AUCUN rang : un troisieme devis brouillon
        // de la meme filiale/annee recoit le rang immediatement suivant
        // celui de la racine, pas un de plus.
        $troisieme = $this->creerDevisBrouillon();
        $numeroTroisieme = (new NumerotationDevis)->attribuer($troisieme);

        [, , , $rangRacine] = explode('-', $racine->numero);
        [, , , $rangTroisieme] = explode('-', $numeroTroisieme);

        $this->assertSame(((int) $rangRacine) + 1, (int) $rangTroisieme);
    }

    /**
     * PREUVE EXIGEE PAR LA MISSION — 50 PROCESSUS PHP CONCURRENTS, chacun
     * SA PROPRE connexion PostgreSQL, sur la MEME filiale et la MEME annee.
     * 10 d'entre eux echouent DELIBEREMENT apres allocation (--echouer,
     * ROLLBACK) : le protocole ON CONFLICT DO NOTHING + SELECT ... FOR
     * UPDATE + UPDATE, dans LA MEME transaction que l'ecriture du numero,
     * doit rendre une sequence de 40 numeros CONTIGUS, SANS TROU et SANS
     * DOUBLON, malgre les 10 annulations.
     */
    public function test_cinquante_validations_concurrentes_sans_trou(): void
    {
        $nombreDeProcessus = 50;
        $indexEnEchec = [3, 9, 14, 19, 24, 29, 34, 39, 44, 49]; // 10 echecs repartis.

        $devisParIndex = [];
        for ($i = 0; $i < $nombreDeProcessus; $i++) {
            $devisParIndex[$i] = $this->creerDevisBrouillon();
        }

        $baseDeDonnees = DB::connection()->getDatabaseName();
        $script = __DIR__.'/../../../Support/scripts/allouer-numero-devis.php';

        $processus = [];
        $demarres = [];
        $debutPhase = microtime(true);
        foreach ($devisParIndex as $i => $devis) {
            $arguments = [PHP_BINARY, $script, (string) $devis->getKey()];

            if (in_array($i, $indexEnEchec, true)) {
                $arguments[] = '--echouer';
            }

            $process = new Process($arguments, null, [
                'APP_ENV' => 'testing',
                'DB_CONNECTION' => 'mysql',
                'DB_DATABASE' => $baseDeDonnees,
            ]);
            $process->setTimeout(self::PLAFOND_PAR_PROCESSUS_SECONDES);
            $process->start();
            $demarres[$i] = microtime(true);
            $processus[$i] = $process;
        }

        $sorties = [];
        $durees = [];
        foreach ($processus as $i => $process) {
            $process->wait();
            $durees[$i] = microtime(true) - $demarres[$i];
            $sorties[$i] = trim($process->getOutput());
        }

        $triees = $durees;
        sort($triees);

        fwrite(STDERR, sprintf(
            "\n[RG-32 MESURE] %d processus concurrents : phase %.1f s, plus lent %.1f s, median %.1f s (plafond %d s)\n",
            $nombreDeProcessus,
            microtime(true) - $debutPhase,
            max($durees),
            $triees[intdiv(count($triees), 2)],
            self::PLAFOND_PAR_PROCESSUS_SECONDES
        ));

        $numerosAlloues = [];
        foreach ($sorties as $i => $sortie) {
            if (in_array($i, $indexEnEchec, true)) {
                $this->assertSame('ROLLBACK', $sortie, "Processus #{$i} (echec simule) : sortie inattendue [{$sortie}].");

                continue;
            }

            $this->assertMatchesRegularExpression(
                '/^'.preg_quote($this->filiale->code, '/').'-DEV-\d{4}-\d{4}$/',
                $sortie,
                "Processus #{$i} : sortie inattendue [{$sortie}]."
            );
            $numerosAlloues[] = $sortie;
        }

        $attendu = $nombreDeProcessus - count($indexEnEchec);
        $this->assertCount($attendu, $numerosAlloues, 'Le nombre de succes doit correspondre aux processus non marques --echouer.');

        // ZERO DOUBLON.
        $this->assertCount($attendu, array_unique($numerosAlloues), 'Deux processus ont recu le meme numero.');

        // SANS TROU : les rangs extraits forment exactement 1..N, contigus.
        $rangs = array_map(static fn (string $numero): int => (int) explode('-', $numero)[3], $numerosAlloues);
        sort($rangs);
        $this->assertSame(range(1, $attendu), $rangs, 'La sequence de rangs doit etre continue, sans trou.');

        // Le compteur en base reflete EXACTEMENT le nombre d'allocations
        // COMMISES : un ROLLBACK n'a jamais avance le compteur au-dela.
        $compteur = DB::table('core_compteur_devis')
            ->where('filiale_id', $this->filiale->getKey())
            ->where('annee', (int) now('UTC')->format('Y'))
            ->first();

        $this->assertNotNull($compteur);
        $this->assertSame($attendu, (int) $compteur->dernier_numero);
    }

    private function creerDevisBrouillon(): Devis
    {
        $tiers = Tiers::factory()->create(['filiale_id' => $this->filiale->getKey()]);
        $piste = Piste::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'tiers_id' => $tiers->getKey(),
            'porteur_id' => $this->auteur->getKey(),
        ]);

        return Devis::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'piste_id' => $piste->getKey(),
            'statut' => 'brouillon',
            'numero' => null,
            'created_by' => $this->auteur->getKey(),
        ]);
    }
}
