<?php

namespace Tests\Feature\Suivi\Services;

use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Modules\Core\Exceptions\ConflitDonnees;
use Modules\Core\Exceptions\DonneeInvalideMetier;
use Modules\Core\Models\Devis;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Groupe;
use Modules\Core\Models\Piste;
use Modules\Core\Models\Utilisateur;
use Modules\Suivi\Models\Article;
use Modules\Suivi\Models\LigneDevis as LigneDevisModele;
use Modules\Suivi\Models\ValidationDevis;
use Modules\Suivi\Services\CalculDevis;
use Modules\Suivi\Services\LigneDevis;
use Modules\Suivi\Services\ParametreFiliale;
use Tests\Support\CreeLesRoles;
use Tests\TestCase;

/**
 * MISSION BACKEND-L4b — Modules\Suivi\Services\LigneDevis::remplacer.
 * RG-30 (gel du catalogue), RG-33 (immutabilite, garde ET trigger), RG-34
 * (recalcul, arithmetique entiere).
 */
class LigneDevisTest extends TestCase
{
    use CreeLesRoles;
    use RefreshDatabase;

    private Filiale $filiale;

    private Utilisateur $auteur;

    protected function setUp(): void
    {
        parent::setUp();

        $this->creeLesRoles();

        $groupe = Groupe::factory()->create();
        $this->filiale = Filiale::factory()->for($groupe)->create();
        $this->auteur = Utilisateur::factory()->create(['filiale_id' => $this->filiale->getKey()]);
        // Modules\Core\Models\Utilisateur::perimetreCommercial() et
        // ::filialesAutorisees() sont TOUS DEUX conditionnes a un role porte
        // (hasAnyRole(['commercial',...])) : sans role, le Global Scope de
        // TOUT modele Commercial OU Structure rend un ensemble VIDE pour cet
        // utilisateur, y compris pour ses PROPRES ecritures relues ensuite.
        $this->auteur->assignRole('commercial');

        $this->actingAsPourGlobalScope($this->auteur);
    }

    /**
     * Modules\Core\Models\Concerns\AppartientAFiliale derive filiale_id de
     * Auth::user() a la creation : ces tests de service passent par un
     * utilisateur authentifie pour beneficier du meme comportement qu'en
     * HTTP, sans passer par une route.
     */
    private function actingAsPourGlobalScope(Utilisateur $utilisateur): void
    {
        $this->actingAs($utilisateur, 'sanctum');
    }

    private function devisBrouillon(?Piste $piste = null): Devis
    {
        $piste ??= Piste::factory()->create(['filiale_id' => $this->filiale->getKey(), 'porteur_id' => $this->auteur->getKey()]);

        return Devis::factory()->for($piste)->create([
            'filiale_id' => $this->filiale->getKey(),
            'statut' => 'brouillon',
            'created_by' => $this->auteur->getKey(),
        ]);
    }

    // -----------------------------------------------------------------
    // RG-34 — recalcul, arithmetique
    // -----------------------------------------------------------------

    public function test_remplacer_calcule_et_persiste_le_total_ht_de_chaque_ligne(): void
    {
        $devis = $this->devisBrouillon();

        $lignes = (new LigneDevis(app(CalculDevis::class), app(ParametreFiliale::class)))
            ->remplacer($devis, [
                ['designation' => 'Ligne libre', 'quantite' => '2.00', 'prix_unitaire_ht' => 1_500_000, 'taux_tva' => '18.00'],
            ], null, $this->auteur);

        $this->assertCount(1, $lignes);
        $this->assertSame(3_000_000, $lignes->first()->total_ht);
    }

    /**
     * RG-34 — LA REMISE GLOBALE S'APPLIQUE LIGNE PAR LIGNE : des que
     * remise_globale > 0, core.devis.total_ht N'EST PAS la somme naive des
     * suivi.ligne_devis.total_ht (ADR-L4-01). Test d'arithmetique EXIGE par
     * la mission.
     */
    public function test_total_devis_nest_pas_la_somme_naive_des_lignes_quand_remise_globale_positive(): void
    {
        $devis = $this->devisBrouillon();

        $lignes = $this->service()->remplacer($devis, [
            ['designation' => 'Ligne A', 'quantite' => '1.00', 'prix_unitaire_ht' => 100_000, 'taux_tva' => '18.00'],
            ['designation' => 'Ligne B', 'quantite' => '1.00', 'prix_unitaire_ht' => 200_000, 'taux_tva' => '18.00'],
        ], '10.00', $this->auteur);

        $sommeNaive = $lignes->sum('total_ht');
        $devis->refresh();

        $this->assertSame(300_000, $sommeNaive);
        // 10 % de remise globale, appliquee LIGNE PAR LIGNE avec son propre
        // arrondi : 90 000 + 180 000 = 270 000, JAMAIS 300 000.
        $this->assertSame(270_000, $devis->total_ht);
        $this->assertNotSame($sommeNaive, $devis->total_ht);
    }

    public function test_remplacer_sans_remise_globale_le_total_devis_egale_la_somme_des_lignes(): void
    {
        $devis = $this->devisBrouillon();

        $lignes = $this->service()->remplacer($devis, [
            ['designation' => 'Ligne A', 'quantite' => '1.00', 'prix_unitaire_ht' => 100_000, 'taux_tva' => '18.00'],
        ], '0.00', $this->auteur);

        $devis->refresh();

        $this->assertSame($lignes->sum('total_ht'), $devis->total_ht);
    }

    public function test_remplacer_sans_remise_globale_envoyee_conserve_la_remise_en_place(): void
    {
        $devis = $this->devisBrouillon();
        $devis->remise_globale = '10.00';
        $devis->save();

        $this->service()->remplacer($devis, [
            ['designation' => 'Ligne A', 'quantite' => '1.00', 'prix_unitaire_ht' => 100_000, 'taux_tva' => '18.00'],
        ], null, $this->auteur);

        $devis->refresh();

        $this->assertSame('10.00', (string) $devis->remise_globale);
        $this->assertSame(90_000, $devis->total_ht);
    }

    public function test_remplacer_propage_montant_ligne_hors_bornes(): void
    {
        $devis = $this->devisBrouillon();

        $this->expectException(DonneeInvalideMetier::class);

        try {
            $this->service()->remplacer($devis, [
                ['designation' => 'Ligne demesuree', 'quantite' => '10000.00', 'prix_unitaire_ht' => 1_000_000_000, 'taux_tva' => '18.00'],
            ], null, $this->auteur);
        } catch (DonneeInvalideMetier $exception) {
            $this->assertSame('montant_ligne_hors_bornes', $exception->codeMetier);

            throw $exception;
        }
    }

    /**
     * ARCHI-L4 standards.pagination — la borne de 200 lignes est portee
     * DEUX FOIS : par la FormRequest (422 de forme) ET par le service (422
     * code 'trop_de_lignes'), atteignable par un appel interne qui n'est
     * pas passe par la FormRequest.
     */
    public function test_remplacer_refuse_plus_de_200_lignes_meme_hors_formrequest(): void
    {
        $devis = $this->devisBrouillon();

        $lignes = [];
        for ($i = 0; $i < 201; $i++) {
            $lignes[] = ['designation' => 'Ligne '.$i, 'quantite' => '1.00', 'prix_unitaire_ht' => 1000, 'taux_tva' => '18.00'];
        }

        $this->expectException(DonneeInvalideMetier::class);

        try {
            $this->service()->remplacer($devis, $lignes, null, $this->auteur);
        } catch (DonneeInvalideMetier $exception) {
            $this->assertSame('trop_de_lignes', $exception->codeMetier);

            throw $exception;
        }
    }

    // -----------------------------------------------------------------
    // RG-30 — gel du catalogue
    // -----------------------------------------------------------------

    public function test_gel_du_catalogue_modifier_larticle_apres_coup_ne_change_pas_la_ligne(): void
    {
        $article = Article::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'designation' => 'Designation initiale',
            'prix_ht' => 500_000,
            'taux_tva' => '18.00',
        ]);

        $devis = $this->devisBrouillon();

        $lignes = $this->service()->remplacer($devis, [
            ['article_id' => $article->getKey(), 'quantite' => '1.00'],
        ], null, $this->auteur);

        $ligne = $lignes->first();
        $this->assertSame('Designation initiale', $ligne->designation);
        $this->assertSame(500_000, $ligne->prix_unitaire_ht);
        $this->assertSame('18.00', $ligne->taux_tva);

        // L'article change APRES la creation de la ligne.
        $article->update(['designation' => 'Designation modifiee', 'prix_ht' => 999_999, 'taux_tva' => '0.00']);

        $ligne->refresh();
        $this->assertSame('Designation initiale', $ligne->designation);
        $this->assertSame(500_000, $ligne->prix_unitaire_ht);
        $this->assertSame('18.00', $ligne->taux_tva);
    }

    public function test_ligne_libre_hors_catalogue_est_refusee_si_le_parametre_de_filiale_le_dit(): void
    {
        \Modules\Core\Models\ParametreFiliale::query()->create([
            'filiale_id' => $this->filiale->getKey(),
            'cle' => 'lignes_libres_autorisees',
            'valeur' => '0',
            'type' => 'booleen',
            'module' => 'suivi',
        ]);

        $devis = $this->devisBrouillon();

        $this->expectException(DonneeInvalideMetier::class);

        try {
            $this->service()->remplacer($devis, [
                ['designation' => 'Ligne libre', 'quantite' => '1.00', 'prix_unitaire_ht' => 10_000, 'taux_tva' => '18.00'],
            ], null, $this->auteur);
        } catch (DonneeInvalideMetier $exception) {
            $this->assertSame('lignes_libres_non_autorisees', $exception->codeMetier);

            throw $exception;
        }
    }

    // -----------------------------------------------------------------
    // RG-33 — immutabilite : garde de service ET trigger PostgreSQL
    // -----------------------------------------------------------------

    public function test_garde_de_service_refuse_un_devis_fige(): void
    {
        $devis = $this->devisBrouillon();
        $devis->statut = 'valide';
        $devis->save();

        $this->expectException(ConflitDonnees::class);

        try {
            $this->service()->remplacer($devis, [], null, $this->auteur);
        } catch (ConflitDonnees $exception) {
            $this->assertSame('devis_non_modifiable', $exception->codeMetier);

            throw $exception;
        }
    }

    public function test_garde_de_service_refuse_un_devis_en_validation_avec_une_ligne_en_attente(): void
    {
        $devis = $this->devisBrouillon();
        $devis->statut = 'en_validation';
        $devis->save();

        ValidationDevis::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'devis_id' => $devis->getKey(),
            'niveau' => 1,
            'decision' => 'en_attente',
        ]);

        $this->expectException(ConflitDonnees::class);

        try {
            $this->service()->remplacer($devis, [], null, $this->auteur);
        } catch (ConflitDonnees $exception) {
            $this->assertSame('devis_non_modifiable', $exception->codeMetier);

            throw $exception;
        }
    }

    /**
     * ADR-L4-05 — PREUVE EXIGEE PAR ARCHI-L4 : tenter l'ecriture interdite
     * EN SQL DIRECT (hors service, hors garde applicative) et attendre le
     * refus du TRIGGER trg_ligne_devis_immuable, SQLSTATE 23000 — pas
     * seulement la garde de service (test precedent).
     */
    public function test_trigger_postgresql_refuse_une_ecriture_sql_directe_sur_un_devis_fige(): void
    {
        $devis = $this->devisBrouillon();
        $devis->statut = 'valide';
        $devis->save();

        $this->expectException(QueryException::class);

        try {
            DB::table('suivi.ligne_devis')->insert([
                'filiale_id' => $this->filiale->getKey(),
                'devis_id' => $devis->getKey(),
                'designation' => 'Insertion SQL directe interdite',
                'quantite' => '1.00',
                'prix_unitaire_ht' => 1000,
                'remise_pct' => '0.00',
                'taux_tva' => '18.00',
                'total_ht' => 1000,
                'ordre' => 0,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        } catch (QueryException $exception) {
            $this->assertSame('23000', $exception->errorInfo[0] ?? null);
            $this->assertStringContainsString('RG-33', $exception->getMessage());

            throw $exception;
        }
    }

    public function test_trigger_postgresql_autorise_lecriture_sql_directe_sur_un_brouillon(): void
    {
        $devis = $this->devisBrouillon();

        DB::table('suivi.ligne_devis')->insert([
            'filiale_id' => $this->filiale->getKey(),
            'devis_id' => $devis->getKey(),
            'designation' => 'Insertion SQL directe autorisee',
            'quantite' => '1.00',
            'prix_unitaire_ht' => 1000,
            'remise_pct' => '0.00',
            'taux_tva' => '18.00',
            'total_ht' => 1000,
            'ordre' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->assertDatabaseHas('suivi.ligne_devis', ['devis_id' => $devis->getKey()]);
    }

    // -----------------------------------------------------------------
    // Remplacement d'ensemble — suppression physique bornee
    // -----------------------------------------------------------------

    public function test_remplacer_supprime_physiquement_les_lignes_retirees(): void
    {
        $devis = $this->devisBrouillon();

        $this->service()->remplacer($devis, [
            ['designation' => 'Ligne 1', 'quantite' => '1.00', 'prix_unitaire_ht' => 1000, 'taux_tva' => '18.00'],
            ['designation' => 'Ligne 2', 'quantite' => '1.00', 'prix_unitaire_ht' => 2000, 'taux_tva' => '18.00'],
        ], null, $this->auteur);

        $this->assertSame(2, LigneDevisModele::query()->where('devis_id', $devis->getKey())->count());

        $this->service()->remplacer($devis, [
            ['designation' => 'Seule restante', 'quantite' => '1.00', 'prix_unitaire_ht' => 3000, 'taux_tva' => '18.00'],
        ], null, $this->auteur);

        $restantes = LigneDevisModele::query()->where('devis_id', $devis->getKey())->get();
        $this->assertCount(1, $restantes);
        $this->assertSame('Seule restante', $restantes->first()->designation);
    }

    private function service(): LigneDevis
    {
        return app(LigneDevis::class);
    }
}
