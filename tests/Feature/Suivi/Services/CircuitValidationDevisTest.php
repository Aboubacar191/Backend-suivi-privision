<?php

namespace Tests\Feature\Suivi\Services;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Core\Contracts\EmetteurNotification;
use Modules\Core\Exceptions\ConflitDonnees;
use Modules\Core\Exceptions\RefusMetier;
use Modules\Core\Models\Devis;
use Modules\Core\Models\Equipe;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Groupe;
use Modules\Core\Models\ParametreFiliale as ParametreFilialeModele;
use Modules\Core\Models\Piste;
use Modules\Core\Models\Tiers;
use Modules\Core\Models\Utilisateur;
use Modules\Core\Services\ResolutionDestinataires;
use Modules\Suivi\Models\ValidationDevis;
use Modules\Suivi\Services\CircuitValidationDevis;
use Modules\Suivi\Services\ControleRemise;
use Modules\Suivi\Services\NumerotationDevis;
use Modules\Suivi\Services\ParametreFiliale;
use Tests\Support\CreeLesRoles;
use Tests\TestCase;

/**
 * ARCHI-L4 § ADR-L4-04, ADR-L4-02 — circuit de validation complet : les
 * transitions RG-31/RG-32/RG-33, le valideur-auteur refuse, l'auto-
 * validation dirigeant (ARB-L4-02, decision MOA du 17/09/2026), et la file
 * d'attente a cinq conditions conjointes (ARB-L4-07).
 */
class CircuitValidationDevisTest extends TestCase
{
    use CreeLesRoles;
    use RefreshDatabase;

    private Filiale $filiale;

    private Equipe $equipe;

    private CircuitValidationDevis $service;

    protected function setUp(): void
    {
        parent::setUp();

        $this->creeLesRoles();

        $this->filiale = Filiale::factory()->for(Groupe::factory())->create();
        $this->equipe = Equipe::factory()->for($this->filiale, 'filiale')->create();

        $this->creerSeuils(5_000_000, 20_000_000);

        $this->service = new CircuitValidationDevis(
            new ControleRemise(new ParametreFiliale),
            new NumerotationDevis,
            app(EmetteurNotification::class),
            app(ResolutionDestinataires::class),
        );
    }

    public function test_soumettre_sans_declencheur_valide_immediatement_avec_numero(): void
    {
        $auteur = $this->creerUtilisateur('commercial');
        $devis = $this->creerDevisBrouillon($auteur);

        $resultat = $this->service->soumettre($devis, [$this->ligneSage()], totalHt: 100_000);

        $this->assertSame('valide', $resultat['statut']);
        $this->assertNotNull($resultat['numero']);
        $this->assertFalse($resultat['auto_validee']);
        $this->assertSame([], $resultat['motifs_declenchement']);

        $devis->refresh();
        $this->assertSame('valide', $devis->statut);
        $this->assertNotNull($devis->numero);
        $this->assertSame(0, ValidationDevis::query()->where('devis_id', $devis->getKey())->count());
    }

    public function test_soumettre_avec_declencheur_niveau_1_seul_ouvre_une_ligne_en_attente(): void
    {
        $auteur = $this->creerUtilisateur('commercial');
        $devis = $this->creerDevisBrouillon($auteur);

        $resultat = $this->service->soumettre($devis, [$this->ligneHorsCatalogue()], totalHt: 100_000);

        $this->assertSame('en_validation', $resultat['statut']);
        $this->assertNull($resultat['numero']);
        $this->assertFalse($resultat['auto_validee']);

        $devis->refresh();
        $this->assertSame('en_validation', $devis->statut);
        $this->assertNull($devis->numero);

        $lignes = ValidationDevis::query()->where('devis_id', $devis->getKey())->get();
        $this->assertCount(1, $lignes);
        $this->assertSame(1, $lignes->first()->niveau);
        $this->assertSame('en_attente', $lignes->first()->decision);
        $this->assertSame('ligne_hors_catalogue', $lignes->first()->motif_declenchement);
    }

    public function test_soumettre_au_dela_du_seuil_2_ouvre_les_deux_niveaux(): void
    {
        $auteur = $this->creerUtilisateur('commercial');
        $devis = $this->creerDevisBrouillon($auteur);

        $this->service->soumettre($devis, [$this->ligneSage()], totalHt: 21_000_000);

        $niveaux = ValidationDevis::query()->where('devis_id', $devis->getKey())->pluck('niveau')->sort()->values()->all();
        $this->assertSame([1, 2], $niveaux);
    }

    /**
     * ARB-L4-02 — decision MOA du 17/09/2026 : l'auteur DG_FILIALE qui
     * declenche le niveau 2 est AUTO-VALIDE, aucune ligne creee.
     */
    public function test_auteur_dg_filiale_au_dela_du_seuil_2_est_auto_valide(): void
    {
        $auteurDg = $this->creerUtilisateur('dg_filiale');
        $devis = $this->creerDevisBrouillon($auteurDg);

        $resultat = $this->service->soumettre($devis, [$this->ligneSage()], totalHt: 21_000_000);

        $this->assertSame('valide', $resultat['statut']);
        $this->assertNotNull($resultat['numero']);
        $this->assertTrue($resultat['auto_validee']);
        $this->assertNotSame([], $resultat['motifs_declenchement']);

        $devis->refresh();
        $this->assertSame('valide', $devis->statut);
        $this->assertSame(0, ValidationDevis::query()->where('devis_id', $devis->getKey())->count());
    }

    /**
     * AMB-L4-11 — un devis de dg_filiale qui ne declenche QUE le niveau 1
     * suit le circuit NORMAL, il n'est PAS auto-valide.
     */
    public function test_auteur_dg_filiale_ne_declenchant_que_le_niveau_1_suit_le_circuit_normal(): void
    {
        $auteurDg = $this->creerUtilisateur('dg_filiale');
        $devis = $this->creerDevisBrouillon($auteurDg);

        $resultat = $this->service->soumettre($devis, [$this->ligneHorsCatalogue()], totalHt: 100_000);

        $this->assertSame('en_validation', $resultat['statut']);
        $this->assertFalse($resultat['auto_validee']);
        $this->assertSame(1, ValidationDevis::query()->where('devis_id', $devis->getKey())->count());
    }

    public function test_soumettre_un_devis_sans_lignes_est_refuse(): void
    {
        $auteur = $this->creerUtilisateur('commercial');
        $devis = $this->creerDevisBrouillon($auteur);

        try {
            $this->service->soumettre($devis, [], totalHt: 0);
            $this->fail('ConflitDonnees attendue (devis_sans_lignes).');
        } catch (ConflitDonnees $exception) {
            $this->assertSame('devis_sans_lignes', $exception->codeMetier);
        }
    }

    public function test_soumettre_un_devis_sans_auteur_est_refuse(): void
    {
        $devis = $this->creerDevisBrouillon(null);

        try {
            $this->service->soumettre($devis, [$this->ligneSage()], totalHt: 100_000);
            $this->fail('ConflitDonnees attendue (devis_sans_auteur).');
        } catch (ConflitDonnees $exception) {
            $this->assertSame('devis_sans_auteur', $exception->codeMetier);
        }
    }

    public function test_soumettre_un_devis_non_brouillon_est_refuse(): void
    {
        $auteur = $this->creerUtilisateur('commercial');
        $devis = $this->creerDevisBrouillon($auteur);
        $devis->statut = 'en_validation';
        $devis->save();

        try {
            $this->service->soumettre($devis, [$this->ligneSage()], totalHt: 100_000);
            $this->fail('ConflitDonnees attendue (devis_non_modifiable).');
        } catch (ConflitDonnees $exception) {
            $this->assertSame('devis_non_modifiable', $exception->codeMetier);
        }
    }

    public function test_valider_le_dernier_niveau_requis_numerote_le_devis(): void
    {
        $auteur = $this->creerUtilisateur('commercial', equipe: $this->equipe);
        $devis = $this->creerDevisBrouillon($auteur);
        $this->service->soumettre($devis, [$this->ligneHorsCatalogue()], totalHt: 100_000);

        $validation = ValidationDevis::query()->where('devis_id', $devis->getKey())->first();
        $responsable = $this->creerUtilisateur('responsable_commercial', equipe: $this->equipe);

        $decidee = $this->service->valider($validation, $responsable, 'Conforme.');

        $this->assertSame('approuve', $decidee->decision);
        $this->assertSame($responsable->getKey(), $decidee->valideur_id);
        $this->assertNotNull($decidee->decide_at);

        $devis->refresh();
        $this->assertSame('valide', $devis->statut);
        $this->assertNotNull($devis->numero);
    }

    public function test_valider_un_niveau_intermediaire_ne_numerote_pas_encore(): void
    {
        $auteur = $this->creerUtilisateur('commercial', equipe: $this->equipe);
        $devis = $this->creerDevisBrouillon($auteur);
        $this->service->soumettre($devis, [$this->ligneSage()], totalHt: 21_000_000);

        $niveau1 = ValidationDevis::query()->where('devis_id', $devis->getKey())->where('niveau', 1)->first();
        $responsable = $this->creerUtilisateur('responsable_commercial', equipe: $this->equipe);
        $this->service->valider($niveau1, $responsable);

        $devis->refresh();
        $this->assertSame('en_validation', $devis->statut, 'Le niveau 2 reste a decider : pas encore numerote.');
        $this->assertNull($devis->numero);

        $niveau2 = ValidationDevis::query()->where('devis_id', $devis->getKey())->where('niveau', 2)->first();
        $dg = $this->creerUtilisateur('dg_filiale');
        $this->service->valider($niveau2, $dg);

        $devis->refresh();
        $this->assertSame('valide', $devis->statut);
        $this->assertNotNull($devis->numero);
    }

    public function test_rejeter_ramene_le_devis_en_brouillon_sans_numero_et_rejette_les_autres_lignes(): void
    {
        $auteur = $this->creerUtilisateur('commercial');
        $devis = $this->creerDevisBrouillon($auteur);
        $this->service->soumettre($devis, [$this->ligneSage()], totalHt: 21_000_000);

        $niveau1 = ValidationDevis::query()->where('devis_id', $devis->getKey())->where('niveau', 1)->first();
        $dg = $this->creerUtilisateur('dg_filiale');

        $this->service->rejeter($niveau1, $dg, 'Remise a revoir.');

        $devis->refresh();
        $this->assertSame('brouillon', $devis->statut);
        $this->assertNull($devis->numero);

        $lignes = ValidationDevis::query()->where('devis_id', $devis->getKey())->get();
        $this->assertTrue($lignes->every(fn (ValidationDevis $l): bool => $l->decision === 'rejete'), 'Aucune ligne en_attente ne doit survivre (RG-31).');
    }

    public function test_valideur_ne_peut_pas_valider_son_propre_devis(): void
    {
        $auteur = $this->creerUtilisateur('responsable_commercial', equipe: $this->equipe);
        $devis = $this->creerDevisBrouillon($auteur);
        $this->service->soumettre($devis, [$this->ligneHorsCatalogue()], totalHt: 100_000);

        $validation = ValidationDevis::query()->where('devis_id', $devis->getKey())->first();

        try {
            $this->service->valider($validation, $auteur);
            $this->fail('RefusMetier attendue (valideur_est_l_auteur).');
        } catch (RefusMetier $exception) {
            $this->assertSame('valideur_est_l_auteur', $exception->codeMetier);
        }
    }

    public function test_valider_une_decision_deja_prise_est_refuse(): void
    {
        $auteur = $this->creerUtilisateur('commercial', equipe: $this->equipe);
        $devis = $this->creerDevisBrouillon($auteur);
        $this->service->soumettre($devis, [$this->ligneHorsCatalogue()], totalHt: 100_000);

        $validation = ValidationDevis::query()->where('devis_id', $devis->getKey())->first();
        $responsable = $this->creerUtilisateur('responsable_commercial', equipe: $this->equipe);
        $this->service->valider($validation, $responsable);

        $autreResponsable = $this->creerUtilisateur('responsable_commercial', equipe: $this->equipe);

        try {
            $this->service->valider($validation->fresh(), $autreResponsable);
            $this->fail('ConflitDonnees attendue (validation_deja_decidee).');
        } catch (ConflitDonnees $exception) {
            $this->assertSame('validation_deja_decidee', $exception->codeMetier);
        }
    }

    /**
     * ARB-L4-07 — cinq conditions conjointes : l'auteur exclu de sa propre
     * file, le niveau non decidable par son role absent, le niveau 2
     * absent tant que le niveau 1 est en attente.
     */
    public function test_file_dattente_applique_les_cinq_conditions(): void
    {
        $auteur = $this->creerUtilisateur('commercial', equipe: $this->equipe);
        $devisNiveau1 = $this->creerDevisBrouillon($auteur);
        $this->service->soumettre($devisNiveau1, [$this->ligneHorsCatalogue()], totalHt: 100_000);

        $devisDeuxNiveaux = $this->creerDevisBrouillon($auteur);
        $this->service->soumettre($devisDeuxNiveaux, [$this->ligneSage()], totalHt: 21_000_000);

        $responsable = $this->creerUtilisateur('responsable_commercial', equipe: $this->equipe);
        $dg = $this->creerUtilisateur('dg_filiale');

        // Le responsable ne voit QUE le niveau 1 des DEUX devis (jamais le niveau 2).
        $fileResponsable = $this->service->fileAttente($responsable);
        $this->assertTrue($fileResponsable->every(fn (ValidationDevis $l): bool => $l->niveau === 1));
        $this->assertCount(2, $fileResponsable);

        // Le DG voit le niveau 1 du premier devis, et SEULEMENT le niveau 1
        // du second (le niveau 2 n'est pas encore decidable : condition 5).
        $fileDg = $this->service->fileAttente($dg);
        $this->assertCount(2, $fileDg);
        $this->assertTrue($fileDg->every(fn (ValidationDevis $l): bool => $l->niveau === 1));

        // L'auteur ne voit RIEN de son propre devis (condition 4), meme s'il porte responsable_commercial.
        $auteur->assignRole('responsable_commercial');
        $fileAuteur = $this->service->fileAttente($auteur);
        $this->assertCount(0, $fileAuteur);

        // Apres approbation du niveau 1 du devis a deux niveaux, le niveau 2
        // apparait pour le DG — EN PLUS du niveau 1 du premier devis, resté
        // en_attente et jamais retire par cette approbation.
        $niveau1DuDeuxNiveaux = ValidationDevis::query()->where('devis_id', $devisDeuxNiveaux->getKey())->where('niveau', 1)->first();
        $this->service->valider($niveau1DuDeuxNiveaux, $dg);

        $fileDgApres = $this->service->fileAttente($dg);
        $this->assertCount(2, $fileDgApres);
        $this->assertTrue($fileDgApres->contains(fn (ValidationDevis $l): bool => $l->devis_id === $devisDeuxNiveaux->getKey() && $l->niveau === 2));
        $this->assertTrue($fileDgApres->contains(fn (ValidationDevis $l): bool => $l->devis_id === $devisNiveau1->getKey() && $l->niveau === 1));
    }

    public function test_file_dattente_triee_par_created_at_puis_niveau_puis_id(): void
    {
        $auteur = $this->creerUtilisateur('commercial');
        $devisA = $this->creerDevisBrouillon($auteur);
        $this->service->soumettre($devisA, [$this->ligneSage()], totalHt: 21_000_000);

        $devisB = $this->creerDevisBrouillon($auteur);
        $this->service->soumettre($devisB, [$this->ligneHorsCatalogue()], totalHt: 100_000);

        $dg = $this->creerUtilisateur('dg_filiale');
        $file = $this->service->fileAttente($dg);

        // devisA (soumis en premier) : niveau 1 avant devisB, puis devisB.
        $this->assertSame($devisA->getKey(), $file->first()->devis_id);
        $this->assertSame($devisB->getKey(), $file->last()->devis_id);
    }

    /**
     * @return array{article_id: ?int, prix_unitaire_ht: int, remise_pct: string, prix_plancher: ?int, remise_max: ?string}
     */
    private function ligneSage(): array
    {
        return ['article_id' => 1, 'prix_unitaire_ht' => 100_000, 'remise_pct' => '0.00', 'prix_plancher' => null, 'remise_max' => null];
    }

    /**
     * @return array{article_id: ?int, prix_unitaire_ht: int, remise_pct: string, prix_plancher: ?int, remise_max: ?string}
     */
    private function ligneHorsCatalogue(): array
    {
        return ['article_id' => null, 'prix_unitaire_ht' => 100_000, 'remise_pct' => '0.00', 'prix_plancher' => null, 'remise_max' => null];
    }

    private function creerUtilisateur(string $role, ?Equipe $equipe = null): Utilisateur
    {
        $utilisateur = Utilisateur::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'equipe_id' => $equipe?->getKey(),
        ]);
        $utilisateur->assignRole($role);

        return $utilisateur;
    }

    private function creerDevisBrouillon(?Utilisateur $auteur): Devis
    {
        $tiers = Tiers::factory()->create(['filiale_id' => $this->filiale->getKey()]);
        $piste = Piste::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'tiers_id' => $tiers->getKey(),
            'porteur_id' => $auteur?->getKey() ?? Utilisateur::factory()->create(['filiale_id' => $this->filiale->getKey()])->getKey(),
        ]);

        return Devis::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'piste_id' => $piste->getKey(),
            'statut' => 'brouillon',
            'numero' => null,
            'created_by' => $auteur?->getKey(),
        ]);
    }

    private function creerSeuils(int $niveau1, int $niveau2): void
    {
        ParametreFilialeModele::query()->create([
            'filiale_id' => $this->filiale->getKey(),
            'cle' => 'seuil_validation_devis_niveau_1',
            'valeur' => (string) $niveau1,
            'type' => 'montant',
            'module' => 'suivi',
        ]);

        ParametreFilialeModele::query()->create([
            'filiale_id' => $this->filiale->getKey(),
            'cle' => 'seuil_validation_devis_niveau_2',
            'valeur' => (string) $niveau2,
            'type' => 'montant',
            'module' => 'suivi',
        ]);
    }
}
