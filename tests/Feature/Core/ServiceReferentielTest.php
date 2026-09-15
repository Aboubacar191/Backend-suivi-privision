<?php

namespace Tests\Feature\Core;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Core\Exceptions\SuppressionReferentielInterdite;
use Modules\Core\Models\CategorieSolution;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\FonctionDecisionnelle;
use Modules\Core\Models\Groupe;
use Modules\Core\Models\MotifPerte;
use Modules\Core\Models\OrigineContact;
use Modules\Core\Models\Referentiel;
use Modules\Core\Models\TypeActivite;
use Modules\Core\Models\Utilisateur;
use Modules\Core\Services\ServiceReferentiel;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * ADR-L1-06 — jeu de tests PARAMETRE sur les cinq referentiels : le meme
 * code tourne cinq fois, une divergence entre les cinq controleurs/modeles
 * se voit des le premier passage. EF-2.1 a EF-2.5, US-17, RG-18, CA-23,
 * CA-24.
 *
 * @param  class-string<Referentiel>  $modele
 */
class ServiceReferentielTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return array<string, array{0: class-string<Referentiel>}>
     */
    public static function referentiels(): array
    {
        return [
            'origine_contact' => [OrigineContact::class],
            'fonction_decisionnelle' => [FonctionDecisionnelle::class],
            'categorie_solution' => [CategorieSolution::class],
            'motif_perte' => [MotifPerte::class],
            'type_activite' => [TypeActivite::class],
        ];
    }

    #[DataProvider('referentiels')]
    public function test_creation_reussit_sur_la_filiale_du_createur(string $modele): void
    {
        $groupe = Groupe::factory()->create();
        $filiale = Filiale::factory()->for($groupe)->create();
        $auteur = Utilisateur::factory()->for($filiale, 'filiale')->create();
        $this->actingAs($auteur, 'sanctum');

        $ligne = app(ServiceReferentiel::class)->creer($modele, [
            'filiale_id' => $filiale->getKey(),
            'libelle' => 'Element de test',
            'ordre' => 1,
        ], $auteur);

        $this->assertSame($filiale->getKey(), $ligne->filiale_id);
        $this->assertSame($auteur->getKey(), $ligne->created_by);
        $this->assertDatabaseHas($ligne->getTable(), ['id' => $ligne->getKey()]);
    }

    #[DataProvider('referentiels')]
    public function test_les_referentiels_dune_filiale_b_restent_invisibles_a_la_filiale_a(string $modele): void
    {
        $groupe = Groupe::factory()->create();
        $filialeA = Filiale::factory()->for($groupe)->create();
        $filialeB = Filiale::factory()->for($groupe)->create();

        $modele::factory()->create(['filiale_id' => $filialeA->getKey()]);
        $modele::factory()->create(['filiale_id' => $filialeB->getKey()]);

        $utilisateurA = Utilisateur::factory()->for($filialeA, 'filiale')->create();
        $this->actingAs($utilisateurA, 'sanctum');

        $visibles = app(ServiceReferentiel::class)->liste($modele, 100);

        $this->assertTrue($visibles->collect()->every(fn (Referentiel $r) => $r->filiale_id === $filialeA->getKey()));
    }

    #[DataProvider('referentiels')]
    public function test_desactivation_naboutit_jamais_a_une_suppression_physique(string $modele): void
    {
        $groupe = Groupe::factory()->create();
        $filiale = Filiale::factory()->for($groupe)->create();
        $auteur = Utilisateur::factory()->for($filiale, 'filiale')->create();
        $this->actingAs($auteur, 'sanctum');

        $ligne = $modele::factory()->create(['filiale_id' => $filiale->getKey(), 'actif' => true]);

        $resultat = app(ServiceReferentiel::class)->desactiver($ligne, $auteur);

        $this->assertFalse($resultat->actif);
        $this->assertDatabaseHas($ligne->getTable(), ['id' => $ligne->getKey(), 'actif' => false]);
    }

    #[DataProvider('referentiels')]
    public function test_reordonnancement_modifie_lordre(string $modele): void
    {
        $groupe = Groupe::factory()->create();
        $filiale = Filiale::factory()->for($groupe)->create();
        $auteur = Utilisateur::factory()->for($filiale, 'filiale')->create();
        $this->actingAs($auteur, 'sanctum');

        $ligne = $modele::factory()->create(['filiale_id' => $filiale->getKey(), 'ordre' => 1]);

        $resultat = app(ServiceReferentiel::class)->modifier($ligne, ['ordre' => 9], $auteur);

        $this->assertSame(9, $resultat->ordre);
    }

    // CA-24, RG-18 : AUCUNE suppression physique, jamais — l'evenement
    // Eloquent deleting() leve une exception, pour LES CINQ modeles.
    #[DataProvider('referentiels')]
    public function test_la_suppression_physique_est_toujours_refusee(string $modele): void
    {
        $groupe = Groupe::factory()->create();
        $filiale = Filiale::factory()->for($groupe)->create();
        $ligne = $modele::factory()->create(['filiale_id' => $filiale->getKey()]);

        $this->expectException(SuppressionReferentielInterdite::class);

        $ligne->delete();
    }
}
