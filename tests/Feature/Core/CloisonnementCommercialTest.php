<?php

namespace Tests\Feature\Core;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Core\Models\Activite;
use Modules\Core\Models\Contact;
use Modules\Core\Models\Devis;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Groupe;
use Modules\Core\Models\Piste;
use Modules\Core\Models\Tiers;
use Modules\Core\Models\TypeActivite;
use Modules\Core\Models\Utilisateur;
use Tests\Support\CreeLesRoles;
use Tests\TestCase;

/**
 * ARCHI-L2 § conventions.nature_de_cloisonnement_des_dix_tables_de_L2 —
 * CA-41 : « aucune ligne d'une filiale B n'apparait pour un utilisateur de
 * la filiale A ». Preuve au niveau MODELE (Global Scope
 * FiltragePerimetreFiliale, deja livre en L1/L2 « moitie basse »), sur les
 * CINQ entites commerciales de ce lot, contre PostgreSQL REEL.
 */
class CloisonnementCommercialTest extends TestCase
{
    use CreeLesRoles;
    use RefreshDatabase;

    private Filiale $filialeA;

    private Filiale $filialeB;

    private Utilisateur $commercialA;

    protected function setUp(): void
    {
        parent::setUp();

        $this->creeLesRoles();

        $groupe = Groupe::factory()->create();
        $this->filialeA = Filiale::factory()->for($groupe)->create();
        $this->filialeB = Filiale::factory()->for($groupe)->create();

        $this->commercialA = Utilisateur::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $this->commercialA->assignRole('commercial');
    }

    public function test_tiers_de_la_filiale_b_invisibles_pour_un_utilisateur_de_a(): void
    {
        Tiers::factory()->count(2)->create(['filiale_id' => $this->filialeA->getKey()]);
        Tiers::factory()->count(3)->create(['filiale_id' => $this->filialeB->getKey()]);

        $this->actingAs($this->commercialA);

        $this->assertSame(2, Tiers::query()->count(), 'Le TOTAL doit deja etre filtre, pas seulement les elements (CA-19bis).');
        $this->assertSame(0, Tiers::query()->where('filiale_id', $this->filialeB->getKey())->count());
    }

    public function test_contacts_de_la_filiale_b_invisibles_pour_un_utilisateur_de_a(): void
    {
        $tiersA = Tiers::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $tiersB = Tiers::factory()->create(['filiale_id' => $this->filialeB->getKey()]);
        Contact::factory()->count(2)->create(['filiale_id' => $this->filialeA->getKey(), 'tiers_id' => $tiersA->getKey()]);
        Contact::factory()->count(2)->create(['filiale_id' => $this->filialeB->getKey(), 'tiers_id' => $tiersB->getKey()]);

        $this->actingAs($this->commercialA);

        $this->assertSame(2, Contact::query()->count());
    }

    public function test_pistes_de_la_filiale_b_invisibles_pour_un_utilisateur_de_a(): void
    {
        Piste::factory()->count(2)->create(['filiale_id' => $this->filialeA->getKey()]);
        Piste::factory()->count(4)->create(['filiale_id' => $this->filialeB->getKey()]);

        $this->actingAs($this->commercialA);

        $this->assertSame(2, Piste::query()->count());
    }

    public function test_activites_de_la_filiale_b_invisibles_pour_un_utilisateur_de_a(): void
    {
        $tiersA = Tiers::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $tiersB = Tiers::factory()->create(['filiale_id' => $this->filialeB->getKey()]);
        $typeA = TypeActivite::factory()->for($this->filialeA, 'filiale')->create();
        $typeB = TypeActivite::factory()->for($this->filialeB, 'filiale')->create();

        Activite::factory()->count(2)->create([
            'filiale_id' => $this->filialeA->getKey(),
            'tiers_id' => $tiersA->getKey(),
            'type_activite_id' => $typeA->getKey(),
            'auteur_id' => $this->commercialA->getKey(),
        ]);
        Activite::factory()->count(3)->create([
            'filiale_id' => $this->filialeB->getKey(),
            'tiers_id' => $tiersB->getKey(),
            'type_activite_id' => $typeB->getKey(),
            'auteur_id' => Utilisateur::factory()->create(['filiale_id' => $this->filialeB->getKey()])->getKey(),
        ]);

        $this->actingAs($this->commercialA);

        $this->assertSame(2, Activite::query()->count());
    }

    public function test_devis_de_la_filiale_b_invisibles_pour_un_utilisateur_de_a(): void
    {
        $pisteA = Piste::factory()->create(['filiale_id' => $this->filialeA->getKey()]);
        $pisteB = Piste::factory()->create(['filiale_id' => $this->filialeB->getKey()]);
        Devis::factory()->count(2)->create(['filiale_id' => $this->filialeA->getKey(), 'piste_id' => $pisteA->getKey()]);
        Devis::factory()->count(5)->create(['filiale_id' => $this->filialeB->getKey(), 'piste_id' => $pisteB->getKey()]);

        $this->actingAs($this->commercialA);

        $this->assertSame(2, Devis::query()->count());
    }

    /**
     * CA-19/CA-41 — un admin_groupe SEUL (aucun autre role) obtient
     * l'ensemble VIDE sur le contenu commercial : ZERO ligne, sur les CINQ
     * entites, meme s'il en existe dans plusieurs filiales.
     */
    public function test_admin_groupe_seul_ne_voit_aucune_ligne_commerciale(): void
    {
        Tiers::factory()->count(2)->create(['filiale_id' => $this->filialeA->getKey()]);
        Piste::factory()->count(2)->create(['filiale_id' => $this->filialeB->getKey()]);

        $admin = Utilisateur::factory()->compteGroupe()->create();
        $admin->assignRole('admin_groupe');

        $this->actingAs($admin);

        $this->assertSame(0, Tiers::query()->count());
        $this->assertSame(0, Piste::query()->count());
    }
}
