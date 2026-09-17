<?php

namespace Tests\Feature\Core\Http;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Core\Models\Activite;
use Modules\Core\Models\Devis;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Groupe;
use Modules\Core\Models\PerimetreSupervision;
use Modules\Core\Models\Piste;
use Modules\Core\Models\Tiers;
use Modules\Core\Models\TypeActivite;
use Modules\Core\Models\Utilisateur;
use Tests\Support\CreeLesRoles;
use Tests\TestCase;

/**
 * API-L2 CA-41, CA-42 — preuve a la frontiere HTTP (au-dela de la preuve
 * deja faite au niveau modele par tests/Feature/Core/CloisonnementCommercialTest.php
 * et tests/Feature/Core/CumulRolesPolicyTest.php, mission L2b) : les QUATRE
 * ressources commerciales de L2 (tiers, pistes, activites, devis), listees,
 * recherchees et consultees via les endpoints REELS du contrat.
 */
class CloisonnementL2HttpTest extends TestCase
{
    use CreeLesRoles;
    use RefreshDatabase;

    private Filiale $filialeA;

    private Filiale $filialeB;

    private Utilisateur $commercialA;

    private Tiers $tiersA;

    private Tiers $tiersB;

    private Piste $pisteA;

    private Piste $pisteB;

    private Activite $activiteA;

    private Activite $activiteB;

    private Devis $devisA;

    private Devis $devisB;

    protected function setUp(): void
    {
        parent::setUp();

        $this->creeLesRoles();

        $groupe = Groupe::factory()->create();
        $this->filialeA = Filiale::factory()->for($groupe)->create();
        $this->filialeB = Filiale::factory()->for($groupe)->create();

        $this->commercialA = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $this->commercialA->assignRole('commercial');

        $this->tiersA = Tiers::factory()->create(['filiale_id' => $this->filialeA->getKey(), 'raison_sociale' => 'Frontiere Alpha', 'titulaire_id' => $this->commercialA->getKey()]);
        $this->tiersB = Tiers::factory()->create(['filiale_id' => $this->filialeB->getKey(), 'raison_sociale' => 'Frontiere Beta']);

        $porteurB = Utilisateur::factory()->create(['filiale_id' => $this->filialeB->getKey()]);

        $this->pisteA = Piste::factory()->create(['filiale_id' => $this->filialeA->getKey(), 'tiers_id' => $this->tiersA->getKey(), 'porteur_id' => $this->commercialA->getKey(), 'intitule' => 'Piste frontiere A']);
        $this->pisteB = Piste::factory()->create(['filiale_id' => $this->filialeB->getKey(), 'tiers_id' => $this->tiersB->getKey(), 'porteur_id' => $porteurB->getKey(), 'intitule' => 'Piste frontiere B']);

        $typeA = TypeActivite::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $typeB = TypeActivite::factory()->create(['filiale_id' => $this->filialeB->getKey()]);

        $this->activiteA = Activite::factory()->create([
            'filiale_id' => $this->filialeA->getKey(),
            'tiers_id' => $this->tiersA->getKey(),
            'type_activite_id' => $typeA->getKey(),
            'auteur_id' => $this->commercialA->getKey(),
        ]);
        $this->activiteB = Activite::factory()->create([
            'filiale_id' => $this->filialeB->getKey(),
            'tiers_id' => $this->tiersB->getKey(),
            'type_activite_id' => $typeB->getKey(),
            'auteur_id' => $porteurB->getKey(),
        ]);

        $this->devisA = Devis::factory()->create(['filiale_id' => $this->filialeA->getKey(), 'piste_id' => $this->pisteA->getKey()]);
        $this->devisB = Devis::factory()->create(['filiale_id' => $this->filialeB->getKey(), 'piste_id' => $this->pisteB->getKey()]);
    }

    private function jeton(Utilisateur $utilisateur): string
    {
        return $utilisateur->createToken('api')->plainTextToken;
    }

    /**
     * CA-41 — listes : aucune ligne de B dans les listes d'un utilisateur
     * de A, sur les quatre ressources.
     */
    public function test_ca41_les_listes_nexposent_aucune_ligne_de_lautre_filiale(): void
    {
        $jeton = $this->jeton($this->commercialA);

        $tiers = $this->withHeader('Authorization', 'Bearer '.$jeton)->getJson('/api/v1/tiers')->json('data');
        $this->assertNotContains($this->tiersB->getKey(), array_column($tiers, 'id'));
        $this->assertContains($this->tiersA->getKey(), array_column($tiers, 'id'));

        $pistes = $this->withHeader('Authorization', 'Bearer '.$jeton)->getJson('/api/v1/pistes')->json('data');
        $this->assertNotContains($this->pisteB->getKey(), array_column($pistes, 'id'));

        $activites = $this->withHeader('Authorization', 'Bearer '.$jeton)->getJson('/api/v1/activites')->json('data');
        $this->assertContains($this->activiteA->getKey(), array_column($activites, 'id'));
        $this->assertNotContains($this->activiteB->getKey(), array_column($activites, 'id'));

        $devis = $this->withHeader('Authorization', 'Bearer '.$jeton)->getJson('/api/v1/devis')->json('data');
        $this->assertContains($this->devisA->getKey(), array_column($devis, 'id'));
        $this->assertNotContains($this->devisB->getKey(), array_column($devis, 'id'));
    }

    /**
     * CA-41 — recherche : q= ne revele jamais un homonyme d'une autre
     * filiale (deja prouve pour la creation via CA-32 ; ici, pour la
     * LECTURE/recherche).
     */
    public function test_ca41_la_recherche_ne_revele_pas_les_lignes_dune_autre_filiale(): void
    {
        $jeton = $this->jeton($this->commercialA);

        $reponse = $this->withHeader('Authorization', 'Bearer '.$jeton)->getJson('/api/v1/tiers?q=Frontiere');
        $reponse->assertOk();

        $ids = array_column($reponse->json('data'), 'id');
        $this->assertContains($this->tiersA->getKey(), $ids);
        $this->assertNotContains($this->tiersB->getKey(), $ids);

        $reponsePistes = $this->withHeader('Authorization', 'Bearer '.$jeton)->getJson('/api/v1/pistes?q=frontiere');
        $idsPistes = array_column($reponsePistes->json('data'), 'id');
        $this->assertContains($this->pisteA->getKey(), $idsPistes);
        $this->assertNotContains($this->pisteB->getKey(), $idsPistes);
    }

    /**
     * CA-41 — consultation directe : GET .../{id} d'une ressource de
     * l'AUTRE filiale rend 404 (jamais 200, jamais un 403 qui confirmerait
     * l'existence de la ligne).
     */
    public function test_ca41_consulter_directement_une_ressource_dune_autre_filiale_rend_404(): void
    {
        $jeton = $this->jeton($this->commercialA);

        $this->withHeader('Authorization', 'Bearer '.$jeton)->getJson('/api/v1/tiers/'.$this->tiersB->getKey())->assertStatus(404);
        $this->withHeader('Authorization', 'Bearer '.$jeton)->getJson('/api/v1/pistes/'.$this->pisteB->getKey())->assertStatus(404);
        $this->withHeader('Authorization', 'Bearer '.$jeton)->getJson('/api/v1/devis/'.$this->devisB->getKey())->assertStatus(404);
    }

    /**
     * CA-41 — meta.total est deja filtre par le perimetre : jamais le total
     * brut de la table (CA-19bis, repris pour L2).
     */
    public function test_ca41_meta_total_est_deja_filtre_par_le_perimetre(): void
    {
        $reponse = $this->withHeader('Authorization', 'Bearer '.$this->jeton($this->commercialA))->getJson('/api/v1/tiers');

        $reponse->assertOk();
        $this->assertSame(1, $reponse->json('meta.total'), 'Un seul tiers pour la filiale A, jamais 2 (A+B).');
    }

    /**
     * CA-42 — un compte cumulant dg_filiale(A) et dirigeant_groupe
     * supervisant B accede a une ressource commerciale de B : ajouter un
     * role ne retire JAMAIS un acces (BUG-L1-14).
     */
    public function test_ca42_cumul_dg_filiale_a_et_dirigeant_groupe_superviseur_de_b_accede_a_b(): void
    {
        $admin = Utilisateur::factory()->compteGroupe()->create();
        $admin->assignRole('admin_groupe');

        $cumule = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $cumule->assignRole(['dg_filiale', 'dirigeant_groupe']);

        PerimetreSupervision::query()->create([
            'utilisateur_id' => $cumule->getKey(),
            'filiale_id' => $this->filialeB->getKey(),
            'attribue_par' => $admin->getKey(),
            'attribue_at' => now(),
        ]);

        $jeton = $this->jeton($cumule);

        // Consultation directe d'une ressource de B : 200, pas 404/403.
        $this->withHeader('Authorization', 'Bearer '.$jeton)->getJson('/api/v1/tiers/'.$this->tiersB->getKey())->assertOk();
        $this->withHeader('Authorization', 'Bearer '.$jeton)->getJson('/api/v1/pistes/'.$this->pisteB->getKey())->assertOk();
        $this->withHeader('Authorization', 'Bearer '.$jeton)->getJson('/api/v1/devis/'.$this->devisB->getKey())->assertOk();

        // Et B apparait dans ses LISTES (union des perimetres, jamais une
        // intersection qui l'aurait exclu au profit de sa propre filiale A).
        $tiers = $this->withHeader('Authorization', 'Bearer '.$jeton)->getJson('/api/v1/tiers')->json('data');
        $this->assertContains($this->tiersB->getKey(), array_column($tiers, 'id'));
        $this->assertContains($this->tiersA->getKey(), array_column($tiers, 'id'), 'A reste visible : le cumul UNIT les perimetres, il ne bascule pas.');
    }

    /**
     * CA-42, volet ecriture : dg_filiale(A) reste ecarte de la modification
     * d'une ressource de B qu'il supervise seulement en LECTURE
     * (dirigeant_groupe) — le cumul n'ouvre pas un droit d'ECRITURE sur B,
     * seulement la LECTURE deja portee par la branche dirigeant_groupe des
     * Policies commerciales (RG-06, docblock de Modules\Core\Policies\TiersPolicy).
     */
    public function test_ca42_le_cumul_nouvre_pas_lecriture_sur_la_filiale_supervisee(): void
    {
        $admin = Utilisateur::factory()->compteGroupe()->create();
        $admin->assignRole('admin_groupe');

        $cumule = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $cumule->assignRole(['dg_filiale', 'dirigeant_groupe']);

        PerimetreSupervision::query()->create([
            'utilisateur_id' => $cumule->getKey(),
            'filiale_id' => $this->filialeB->getKey(),
            'attribue_par' => $admin->getKey(),
            'attribue_at' => now(),
        ]);

        $reponse = $this->withHeader('Authorization', 'Bearer '.$this->jeton($cumule))
            ->patchJson('/api/v1/tiers/'.$this->tiersB->getKey(), ['ville' => 'Bouake']);

        $reponse->assertStatus(403);
    }
}
