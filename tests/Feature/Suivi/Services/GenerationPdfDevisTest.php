<?php

namespace Tests\Feature\Suivi\Services;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Modules\Core\Exceptions\ConflitDonnees;
use Modules\Core\Models\Devis;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Groupe;
use Modules\Core\Models\Piste;
use Modules\Core\Models\Tiers;
use Modules\Suivi\Models\Article;
use Modules\Suivi\Models\LigneDevis;
use Modules\Suivi\Models\ModeleDevis;
use Modules\Suivi\Services\GenerationPdfDevis;
use Tests\TestCase;

/**
 * Mission BACKEND-L4d-2 — Modules\Suivi\Services\GenerationPdfDevis.
 * ADR-L4-02, ADR-L4-06, ADR-L4-07, RG-30, RG-32, ET-12.
 */
class GenerationPdfDevisTest extends TestCase
{
    use RefreshDatabase;

    private Filiale $filiale;

    private Piste $piste;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');

        $groupe = Groupe::factory()->create();
        $this->filiale = Filiale::factory()->for($groupe)->create();
        $tiers = Tiers::factory()->create(['filiale_id' => $this->filiale->getKey()]);
        $this->piste = Piste::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'tiers_id' => $tiers->getKey(),
        ]);
    }

    /**
     * ADR-L4-05 (trigger trg_ligne_devis_immuable) — une ligne ne s'insere
     * QUE sur un devis 'brouillon' ou 'en_validation' : on cree donc le
     * devis brouillon, on lui ajoute sa ligne, PUIS on le fait basculer
     * 'valide' avec un numero (meme sequence que VersionDevisHttpTest).
     */
    private function devisNumerote(string $numero = 'ABJ-DEV-2026-0001', int $nombreDeLignes = 1): Devis
    {
        $devis = Devis::factory()->for($this->piste)->create([
            'filiale_id' => $this->filiale->getKey(),
            'statut' => 'brouillon',
        ]);

        LigneDevis::factory()->count($nombreDeLignes)->for($devis, 'devis')->create(['filiale_id' => $this->filiale->getKey()]);

        $devis->numero = $numero;
        $devis->statut = 'valide';
        $devis->save();

        return $devis->refresh();
    }

    private function service(): GenerationPdfDevis
    {
        return app(GenerationPdfDevis::class);
    }

    public function test_genere_un_pdf_et_ecrit_pdf_path(): void
    {
        $devis = $this->devisNumerote();

        $resultat = $this->service()->genererOuRecuperer($devis);

        $this->assertTrue($resultat['genere']);
        $this->assertNotNull($devis->pdf_path);
        Storage::disk('local')->assertExists($devis->pdf_path);
        $this->assertStringStartsWith(
            'devis/'.$this->filiale->getKey().'/'.$devis->getKey().'/',
            $devis->pdf_path
        );
        $this->assertStringEndsWith('.pdf', $devis->pdf_path);
    }

    /**
     * ADR-L4-06 regle 2 — UN PDF NE SE REGENERE JAMAIS : cas nominal du
     * second appel, pas un echec.
     */
    public function test_ne_regenere_jamais_un_document_deja_genere(): void
    {
        $devis = $this->devisNumerote();
        $this->service()->genererOuRecuperer($devis);
        $chemin = $devis->pdf_path;

        $resultat = $this->service()->genererOuRecuperer($devis);

        $this->assertFalse($resultat['genere']);
        $this->assertSame($chemin, $devis->pdf_path);
        $this->assertCount(
            1,
            Storage::disk('local')->allFiles('devis/'.$this->filiale->getKey().'/'.$devis->getKey())
        );
    }

    public function test_refuse_un_devis_brouillon(): void
    {
        $devis = Devis::factory()->for($this->piste)->create([
            'filiale_id' => $this->filiale->getKey(),
            'statut' => 'brouillon',
        ]);
        LigneDevis::factory()->for($devis, 'devis')->create(['filiale_id' => $this->filiale->getKey()]);

        try {
            $this->service()->genererOuRecuperer($devis);
            $this->fail('ConflitDonnees attendue (devis_non_numerote).');
        } catch (ConflitDonnees $e) {
            $this->assertSame('devis_non_numerote', $e->codeMetier);
        }

        $this->assertNull($devis->pdf_path);
    }

    public function test_refuse_un_devis_en_validation(): void
    {
        $devis = Devis::factory()->for($this->piste)->create([
            'filiale_id' => $this->filiale->getKey(),
            'statut' => 'en_validation',
        ]);
        LigneDevis::factory()->for($devis, 'devis')->create(['filiale_id' => $this->filiale->getKey()]);

        try {
            $this->service()->genererOuRecuperer($devis);
            $this->fail('ConflitDonnees attendue (devis_non_numerote).');
        } catch (ConflitDonnees $e) {
            $this->assertSame('devis_non_numerote', $e->codeMetier);
        }
    }

    public function test_refuse_un_devis_numerote_sans_lignes(): void
    {
        $devis = Devis::factory()->for($this->piste)->create([
            'filiale_id' => $this->filiale->getKey(),
            'statut' => 'valide',
            'numero' => 'ABJ-DEV-2026-0002',
        ]);

        try {
            $this->service()->genererOuRecuperer($devis);
            $this->fail('ConflitDonnees attendue (devis_sans_lignes).');
        } catch (ConflitDonnees $e) {
            $this->assertSame('devis_sans_lignes', $e->codeMetier);
        }
    }

    /**
     * RG-30, ADR-L4-03 — LA PREUVE EXIGEE PAR LA MISSION : modifier
     * l'article APRES la creation de la ligne ne doit RIEN changer au
     * gabarit du PDF, parce que celui-ci ne lit QUE les colonnes deja
     * copiees sur suivi.ligne_devis. Le HTML rendu (avant conversion en
     * PDF binaire) est un texte lisible : c'est une preuve directe, pas une
     * extraction fragile d'un flux PDF compresse.
     */
    public function test_le_gabarit_ne_relit_jamais_larticle_apres_generation(): void
    {
        $article = Article::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'designation' => 'Ancienne designation catalogue',
            'prix_ht' => 111111,
        ]);

        $devis = Devis::factory()->for($this->piste)->create([
            'filiale_id' => $this->filiale->getKey(),
            'statut' => 'brouillon',
        ]);

        LigneDevis::factory()->for($devis, 'devis')->create([
            'filiale_id' => $this->filiale->getKey(),
            'article_id' => $article->getKey(),
            'designation' => 'Designation figee sur la ligne',
            'prix_unitaire_ht' => 222222,
        ]);

        $devis->numero = 'ABJ-DEV-2026-0003';
        $devis->statut = 'valide';
        $devis->save();

        // Le catalogue change APRES la creation de la ligne — c'est le
        // scenario que RG-30 doit rendre sans effet sur le document.
        $article->update([
            'designation' => 'NOUVELLE designation modifiee apres coup',
            'prix_ht' => 999999,
        ]);

        $html = $this->service()->html($devis->refresh());

        $this->assertStringContainsString('Designation figee sur la ligne', $html);
        $this->assertStringContainsString('222222', $html);
        $this->assertStringNotContainsString('NOUVELLE designation modifiee apres coup', $html);
        $this->assertStringNotContainsString('999999', $html);
    }

    /**
     * ADR-L4-06 — ext-gd MESUREE ABSENTE de ce poste (17/09/2026) : le PDF
     * doit se generer SANS LOGO plutot que d'echouer, et l'omission doit
     * etre journalisee.
     */
    public function test_absence_de_ext_gd_omet_le_logo_sans_faire_echouer_la_generation(): void
    {
        $this->assertFalse(extension_loaded('gd'), 'Ce test suppose ext-gd absente (mesure ARCHI-L4 du 17/09/2026).');

        $modele = ModeleDevis::factory()->create(['filiale_id' => $this->filiale->getKey()]);
        Storage::disk('local')->put('logos/'.$this->filiale->getKey().'/logo.png', 'contenu-image-quelconque');
        $modele->update(['logo_path' => 'logos/'.$this->filiale->getKey().'/logo.png']);

        $devis = $this->devisNumerote('ABJ-DEV-2026-0004');

        Log::shouldReceive('warning')
            ->once()
            ->withArgs(fn (string $message): bool => str_contains($message, (string) $devis->getKey()));

        $resultat = $this->service()->genererOuRecuperer($devis);

        $this->assertTrue($resultat['genere']);
    }

    /**
     * ET-12 — BUDGET MESURE, PAS ESTIME : 5 000 ms pour un devis de 50
     * lignes (ADR-L4-06, seuil budget_pdf_ms). Le chiffre observe est
     * rapporte au rapport de livraison, pas seulement verifie ici.
     */
    public function test_budget_et12_50_lignes_sous_5000_ms(): void
    {
        $devis = Devis::factory()->for($this->piste)->create([
            'filiale_id' => $this->filiale->getKey(),
            'statut' => 'brouillon',
        ]);

        LigneDevis::factory()->count(50)->for($devis, 'devis')->create(['filiale_id' => $this->filiale->getKey()]);

        $devis->numero = 'ABJ-DEV-2026-0050';
        $devis->statut = 'valide';
        $devis->save();

        $debut = microtime(true);
        $resultat = $this->service()->genererOuRecuperer($devis->refresh());
        $dureeMs = (microtime(true) - $debut) * 1000;

        $this->assertTrue($resultat['genere']);
        $this->assertLessThan(5000, $dureeMs, sprintf('PDF de 50 lignes genere en %.1f ms, budget ET-12 = 5000 ms.', $dureeMs));

        fwrite(STDERR, sprintf("\n[ET-12 MESURE] PDF 50 lignes : %.1f ms\n", $dureeMs));
    }
}
