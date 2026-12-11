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
use Modules\Core\Models\Utilisateur;
use Modules\Suivi\Models\Article;
use Modules\Suivi\Models\LigneDevis;
use Modules\Suivi\Models\ModeleDevis;
use Modules\Suivi\Models\TexteType;
use Modules\Suivi\Services\GenerationPdfDevis;
use Modules\Suivi\Services\NombreEnLettres;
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
     * copiees sur suivi_ligne_devis. Le HTML rendu (avant conversion en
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

        // RG-30/ADR-L4-03, renforce : AUCUNE occurrence du mot "article"
        // nulle part dans le document rendu, pas seulement des valeurs du
        // catalogue modifiees apres coup — preuve que le gabarit ne nomme
        // meme pas la relation qu'il lui est interdit de lire.
        $this->assertStringNotContainsStringIgnoringCase('article', $html);
    }

    /**
     * Mission « refonte gabarit offre financiere » — EF exemplaire filiale :
     * le commercial PORTEUR de la piste (pas un autre intervenant), le
     * sous-total par section (addition de total_ht DEJA STOCKES, RG-34), le
     * montant en toutes lettres (Modules\Suivi\Services\NombreEnLettres) et
     * les texte_type de la filiale (conditions_paiement, mise_en_service,
     * garantie) apparaissent tous dans le document, et RG-30 (aucune lecture
     * de `article`) reste intact.
     */
    public function test_affiche_le_commercial_porteur_le_sous_total_de_section_et_le_montant_en_lettres(): void
    {
        $porteur = Utilisateur::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'nom' => 'DIABY',
            'prenom' => 'Almamy',
            'telephone' => '+225 07 00 00 00 00',
            'fonction' => 'Directeur General Delegue',
        ]);

        $piste = Piste::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'tiers_id' => $this->piste->tiers_id,
            'porteur_id' => $porteur->getKey(),
        ]);

        TexteType::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'cle' => 'conditions_paiement',
            'contenu' => '70% a la commande, 30% a la livraison',
        ]);
        TexteType::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'cle' => 'mise_en_service',
            'contenu' => 'Equipements disponibles sous 15 jours',
        ]);
        TexteType::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'cle' => 'garantie',
            'contenu' => 'Garantie 12 mois, support inclus',
        ]);

        $devis = Devis::factory()->for($piste)->create([
            'filiale_id' => $this->filiale->getKey(),
            'statut' => 'brouillon',
            'total_ttc' => 2500000,
        ]);

        LigneDevis::factory()->for($devis, 'devis')->create([
            'filiale_id' => $this->filiale->getKey(),
            'section' => 'IPBX',
            'total_ht' => 100000,
        ]);
        LigneDevis::factory()->for($devis, 'devis')->create([
            'filiale_id' => $this->filiale->getKey(),
            'section' => 'TERMINAUX',
            'total_ht' => 30000,
        ]);
        LigneDevis::factory()->for($devis, 'devis')->create([
            'filiale_id' => $this->filiale->getKey(),
            'section' => 'TERMINAUX',
            'total_ht' => 45000,
        ]);

        $devis->numero = 'ABJ-DEV-2026-0010';
        $devis->statut = 'valide';
        $devis->save();

        $html = $this->service()->html($devis->refresh());

        // Commercial PORTEUR de la piste, pas un autre intervenant.
        $this->assertStringContainsString('Almamy', $html);
        $this->assertStringContainsString('DIABY', $html);
        $this->assertStringContainsString('Directeur General Delegue', $html);
        $this->assertStringContainsString('+225 07 00 00 00 00', $html);

        // Sous-total de section : IPBX = 100000, TERMINAUX = 30000 + 45000 = 75000.
        $this->assertStringContainsString('Total IPBX', $html);
        $this->assertStringContainsString('100000', $html);
        $this->assertStringContainsString('Total TERMINAUX', $html);
        $this->assertStringContainsString('75000', $html);

        // Montant en toutes lettres (NombreEnLettres), a partir de total_ttc.
        $montantAttendu = NombreEnLettres::nombreEnLettres(2500000);
        $this->assertStringContainsString($montantAttendu, $html);
        $this->assertStringContainsString('francs CFA TTC', $html);

        // Texte types de la filiale.
        $this->assertStringContainsString('70% a la commande, 30% a la livraison', $html);
        $this->assertStringContainsString('Equipements disponibles sous 15 jours', $html);
        $this->assertStringContainsString('Garantie 12 mois, support inclus', $html);

        // RG-30 — jamais affaibli par cette nouvelle fonctionnalite.
        $this->assertStringNotContainsStringIgnoringCase('article', $html);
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

    // =========================================================================
    // SPEC-DEVIS-2026-0001 (2026-10-09) — sept nouveaux reglages de
    // personnalisation fine du PDF, et le cachet numerise.
    // =========================================================================

    /**
     * GARANTIE DE NON-REGRESSION LA PLUS IMPORTANTE DE CE LOT : un
     * ModeleDevis ENTIEREMENT VIDE (AUCUN des sept nouveaux reglages, et
     * meme AUCUNE LIGNE ModeleDevis du tout, comme avant cette mission)
     * produit un PDF qui affiche EXACTEMENT ce qu'il affichait avant :
     * l'intitule « Devis » (visuellement MAJUSCULE par la regle CSS
     * `text-transform: uppercase`, DIVERGENCE ASSUMEE ET DOCUMENTEE : le
     * contenu brut passe de 'DEVIS' litteral a 'Devis' + CSS, le rendu
     * VISUEL final etant strictement identique), les six libelles de
     * colonnes actuels, et les trois blocs (sous-totaux de section, montant
     * en lettres, signature du commercial) tous visibles par defaut.
     */
    public function test_sans_aucun_reglage_le_rendu_reproduit_exactement_le_gabarit_dorigine(): void
    {
        $porteur = Utilisateur::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'nom' => 'KONE',
            'prenom' => 'Awa',
            'fonction' => 'Commerciale',
        ]);
        $piste = Piste::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'tiers_id' => $this->piste->tiers_id,
            'porteur_id' => $porteur->getKey(),
        ]);

        $devis = Devis::factory()->for($piste)->create([
            'filiale_id' => $this->filiale->getKey(),
            'statut' => 'brouillon',
            'total_ttc' => 100000,
        ]);
        LigneDevis::factory()->for($devis, 'devis')->create([
            'filiale_id' => $this->filiale->getKey(),
            'section' => 'LOT1',
            'total_ht' => 100000,
        ]);
        $devis->numero = 'ABJ-DEV-2026-0099';
        $devis->statut = 'valide';
        $devis->save();

        // AUCUNE ligne suivi_modele_devis pour cette filiale — exactement
        // l'etat d'une filiale qui n'a jamais rien regle.
        $this->assertDatabaseCount('suivi_modele_devis', 0);

        $html = $this->service()->html($devis->refresh());

        // Intitule par defaut : contenu litteral 'Devis' + regle CSS qui le
        // rend visuellement MAJUSCULE, rendu final identique a 'DEVIS'.
        $this->assertStringContainsString('Devis ABJ-DEV-2026-0099', $html);
        $this->assertStringContainsString('text-transform: uppercase', $html);

        // Six libelles de colonnes ACTUELS, inchanges.
        $this->assertStringContainsString('Designation', $html);
        $this->assertStringContainsString('Quantite', $html);
        $this->assertStringContainsString('Prix unitaire HT', $html);
        $this->assertStringContainsString('Remise', $html);
        $this->assertStringContainsString('TVA', $html);
        $this->assertStringContainsString('Total HT', $html);

        // Les trois blocs visibles par defaut.
        $this->assertStringContainsString('Total LOT1', $html); // sous-total de section
        $this->assertStringContainsString('Arrêté le présent devis', $html); // montant en lettres
        $this->assertStringContainsString('KONE', $html); // signature du commercial
        $this->assertStringContainsString('Awa', $html);

        // Aucune couleur d'accent inline quand rien n'est regle.
        $this->assertStringNotContainsString('style="color:', $html);

        // RG-30 — jamais affaibli.
        $this->assertStringNotContainsStringIgnoringCase('article', $html);
    }

    public function test_couleur_principale_personnalisee_sapplique_en_accent(): void
    {
        ModeleDevis::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'couleur_principale' => '#ff0000',
        ]);

        $devis = $this->devisNumerote('ABJ-DEV-2026-0101');

        $html = $this->service()->html($devis->refresh());

        $this->assertStringContainsString('style="color: #ff0000;"', $html);
        $this->assertStringContainsString('border-top: 1px solid #ff0000;', $html);
    }

    public function test_intitule_document_personnalise(): void
    {
        ModeleDevis::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'intitule_document' => 'Proposition commerciale',
        ]);

        $devis = $this->devisNumerote('ABJ-DEV-2026-0102');

        $html = $this->service()->html($devis->refresh());

        $this->assertStringContainsString('Proposition commerciale '.$devis->numero, $html);
    }

    /**
     * L'ORDRE DU TABLEAU EST L'ORDRE D'AFFICHAGE : une liste personnalisee
     * dans un ordre DIFFERENT du defaut doit se retrouver dans le MEME
     * ordre dans le document, jamais retriee.
     */
    public function test_cles_conditions_commerciales_personnalisees_respectent_lordre(): void
    {
        TexteType::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'cle' => 'penalites_retard',
            'contenu' => 'Penalite de 1% par jour de retard',
        ]);
        TexteType::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'cle' => 'conditions_paiement',
            'contenu' => 'Paiement comptant a la livraison',
        ]);

        ModeleDevis::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'cles_conditions_commerciales' => ['penalites_retard', 'conditions_paiement'],
        ]);

        $devis = $this->devisNumerote('ABJ-DEV-2026-0103');

        $html = $this->service()->html($devis->refresh());

        $positionPenalite = strpos($html, 'Penalite de 1% par jour de retard');
        $positionPaiement = strpos($html, 'Paiement comptant a la livraison');

        $this->assertIsInt($positionPenalite);
        $this->assertIsInt($positionPaiement);
        $this->assertLessThan($positionPaiement, $positionPenalite, 'La cle penalites_retard doit apparaitre AVANT conditions_paiement, dans lordre du tableau configure.');
    }

    public function test_libelles_colonnes_personnalises_et_repli_sur_le_defaut_pour_les_cles_non_reglees(): void
    {
        ModeleDevis::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'libelles_colonnes' => ['designation' => 'Produit / Description', 'tva' => null],
        ]);

        $devis = $this->devisNumerote('ABJ-DEV-2026-0104');

        $html = $this->service()->html($devis->refresh());

        $this->assertStringContainsString('Produit / Description', $html);
        $this->assertStringNotContainsString('<th>Designation</th>', $html);
        // tva explicitement null : repli sur le libelle actuel.
        $this->assertStringContainsString('>TVA<', $html);
        // Les cles non reglees retombent sur le defaut.
        $this->assertStringContainsString('Quantite', $html);
        $this->assertStringContainsString('Remise', $html);
        $this->assertStringContainsString('Total HT', $html);
    }

    public function test_afficher_sous_totaux_sections_a_faux_masque_le_sous_total_mais_garde_len_tete_de_section(): void
    {
        ModeleDevis::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'afficher_sous_totaux_sections' => false,
        ]);

        $devis = Devis::factory()->for($this->piste)->create([
            'filiale_id' => $this->filiale->getKey(),
            'statut' => 'brouillon',
        ]);
        LigneDevis::factory()->for($devis, 'devis')->create([
            'filiale_id' => $this->filiale->getKey(),
            'section' => 'LOT_UNIQUE',
            'total_ht' => 50000,
        ]);
        $devis->numero = 'ABJ-DEV-2026-0105';
        $devis->statut = 'valide';
        $devis->save();

        $html = $this->service()->html($devis->refresh());

        $this->assertStringContainsString('LOT_UNIQUE', $html); // en-tete de section conservee
        $this->assertStringNotContainsString('Total LOT_UNIQUE', $html); // sous-total disparu
    }

    public function test_afficher_montant_lettres_a_faux_masque_la_ligne_et_nappelle_pas_le_calcul(): void
    {
        ModeleDevis::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'afficher_montant_lettres' => false,
        ]);

        $devis = $this->devisNumerote('ABJ-DEV-2026-0106');

        $html = $this->service()->html($devis->refresh());

        $this->assertStringNotContainsString('Arrêté le présent devis', $html);
    }

    public function test_afficher_signature_commercial_a_faux_masque_tout_le_bloc_de_cloture(): void
    {
        $porteur = Utilisateur::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'nom' => 'TOURE',
            'prenom' => 'Ibrahim',
        ]);
        $piste = Piste::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'tiers_id' => $this->piste->tiers_id,
            'porteur_id' => $porteur->getKey(),
        ]);

        ModeleDevis::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'afficher_signature_commercial' => false,
        ]);

        $devis = Devis::factory()->for($piste)->create([
            'filiale_id' => $this->filiale->getKey(),
            'statut' => 'brouillon',
        ]);
        LigneDevis::factory()->for($devis, 'devis')->create(['filiale_id' => $this->filiale->getKey()]);
        $devis->numero = 'ABJ-DEV-2026-0107';
        $devis->statut = 'valide';
        $devis->save();

        $html = $this->service()->html($devis->refresh());

        // Le nom du porteur continue d'apparaitre dans l'encadre « Affaire
        // suivie par » (fonctionnalite PREEXISTANTE, non gouvernee par ce
        // flag) : ce qui doit disparaitre est SPECIFIQUEMENT le bloc de
        // cloture. ASSERTIONS SUR L'ATTRIBUT HTML `class="..."`, PAS sur le
        // nom de la classe seul : les regles CSS statiques du <style>
        // ('.signature .nom-commercial { ... }', '.zone-cachet { ... }')
        // contiennent ces memes mots et sont TOUJOURS presentes dans le
        // document (le <style> n'est jamais genere conditionnellement) —
        // une assertion sur le mot nu produirait un FAUX POSITIF.
        $this->assertStringContainsString('Affaire suivie par', $html);
        $this->assertStringNotContainsString('class="signature"', $html);
        $this->assertStringNotContainsString('class="nom-commercial"', $html);
        $this->assertStringNotContainsString('class="zone-cachet"', $html);
    }

    /**
     * MEME GARANTIE EXACTE QUE test_absence_de_ext_gd_omet_le_logo_sans_faire_echouer_la_generation,
     * pour le cachet numerise.
     */
    public function test_absence_de_ext_gd_omet_le_cachet_sans_faire_echouer_la_generation(): void
    {
        $this->assertFalse(extension_loaded('gd'), 'Ce test suppose ext-gd absente (mesure ARCHI-L4 du 17/09/2026).');

        $modele = ModeleDevis::factory()->create(['filiale_id' => $this->filiale->getKey()]);
        Storage::disk('local')->put('cachets/'.$this->filiale->getKey().'/cachet.png', 'contenu-image-quelconque');
        $modele->update(['cachet_path' => 'cachets/'.$this->filiale->getKey().'/cachet.png']);

        $devis = $this->devisNumerote('ABJ-DEV-2026-0108');

        Log::shouldReceive('warning')
            ->once()
            ->withArgs(fn (string $message): bool => str_contains($message, (string) $devis->getKey()) && str_contains($message, 'cachet'));

        $resultat = $this->service()->genererOuRecuperer($devis);

        $this->assertTrue($resultat['genere']);
    }

    /**
     * La zone de signature est TOUJOURS RESERVEE, que cachet_path soit
     * renseigne ou non — meme quand ext-gd est absente (l'image est omise,
     * la zone reste).
     */
    public function test_zone_de_signature_toujours_reservee_meme_sans_cachet(): void
    {
        $porteur = Utilisateur::factory()->create(['filiale_id' => $this->filiale->getKey()]);
        $piste = Piste::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'tiers_id' => $this->piste->tiers_id,
            'porteur_id' => $porteur->getKey(),
        ]);

        $devis = Devis::factory()->for($piste)->create([
            'filiale_id' => $this->filiale->getKey(),
            'statut' => 'brouillon',
        ]);
        LigneDevis::factory()->for($devis, 'devis')->create(['filiale_id' => $this->filiale->getKey()]);
        $devis->numero = 'ABJ-DEV-2026-0109';
        $devis->statut = 'valide';
        $devis->save();

        $html = $this->service()->html($devis->refresh());

        // L'ATTRIBUT HTML, PAS le nom nu (toujours present via la regle CSS
        // statique du <style>, ce qui rendrait ce test vrai meme si le div
        // n'etait jamais rendu).
        $this->assertStringContainsString('class="zone-cachet"', $html);
    }
}
