<?php

namespace Tests\Feature\Core\Services;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Core\Models\Equipe;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Groupe;
use Modules\Core\Models\Piste;
use Modules\Core\Models\Tiers;
use Modules\Core\Models\Utilisateur;
use Modules\Core\Services\ResolutionDestinataires;
use Tests\Support\CreeLesRoles;
use Tests\TestCase;

/**
 * ARCHI-L7 § ADR-L7-02, decision point (2) — les QUATRE resolutions,
 * DERIVEES de tables existantes, et les TROIS regles de bord (inactif,
 * admin_groupe, dirigeant_groupe jamais destinataires).
 */
class ResolutionDestinatairesTest extends TestCase
{
    use CreeLesRoles;
    use RefreshDatabase;

    private ResolutionDestinataires $service;

    private Filiale $filiale;

    protected function setUp(): void
    {
        parent::setUp();

        $this->creeLesRoles();
        $this->service = new ResolutionDestinataires;
        $this->filiale = Filiale::factory()->for(Groupe::factory())->create();
    }

    public function test_porteur_de_piste_rend_le_porteur(): void
    {
        $porteur = Utilisateur::factory()->create(['filiale_id' => $this->filiale->getKey()]);
        $tiers = Tiers::factory()->create(['filiale_id' => $this->filiale->getKey()]);
        $piste = Piste::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'tiers_id' => $tiers->getKey(),
            'porteur_id' => $porteur->getKey(),
        ]);

        $this->assertSame([$porteur->getKey()], $this->service->porteurDePiste($piste));
    }

    public function test_porteur_de_piste_inactif_nest_pas_destinataire(): void
    {
        $porteur = Utilisateur::factory()->inactif()->create(['filiale_id' => $this->filiale->getKey()]);
        $tiers = Tiers::factory()->create(['filiale_id' => $this->filiale->getKey()]);
        $piste = Piste::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'tiers_id' => $tiers->getKey(),
            'porteur_id' => $porteur->getKey(),
        ]);

        $this->assertSame([], $this->service->porteurDePiste($piste));
    }

    public function test_responsable_de_rend_le_responsable_de_lequipe_du_concerne(): void
    {
        $responsable = Utilisateur::factory()->create(['filiale_id' => $this->filiale->getKey()]);
        $equipe = Equipe::factory()->for($this->filiale, 'filiale')->create(['responsable_id' => $responsable->getKey()]);
        $membre = Utilisateur::factory()->create(['filiale_id' => $this->filiale->getKey(), 'equipe_id' => $equipe->getKey()]);

        $this->assertSame([$responsable->getKey()], $this->service->responsableDe($membre));
    }

    public function test_responsable_de_rend_vide_sans_equipe(): void
    {
        $membre = Utilisateur::factory()->create(['filiale_id' => $this->filiale->getKey(), 'equipe_id' => null]);

        $this->assertSame([], $this->service->responsableDe($membre));
    }

    public function test_responsable_de_rend_vide_si_lequipe_na_pas_encore_de_responsable(): void
    {
        $equipe = Equipe::factory()->for($this->filiale, 'filiale')->create(['responsable_id' => null]);
        $membre = Utilisateur::factory()->create(['filiale_id' => $this->filiale->getKey(), 'equipe_id' => $equipe->getKey()]);

        $this->assertSame([], $this->service->responsableDe($membre));
    }

    public function test_responsables_commerciaux_de_filiale_rend_tous_les_porteurs_actifs_du_role(): void
    {
        $rc1 = $this->creerAvecRole('responsable_commercial');
        $rc2 = $this->creerAvecRole('responsable_commercial');
        $autreFiliale = Filiale::factory()->for(Groupe::factory())->create();
        $rcAutreFiliale = $this->creerAvecRole('responsable_commercial', $autreFiliale);
        $commercial = $this->creerAvecRole('commercial');

        $resultat = $this->service->responsablesCommerciauxDeFiliale($this->filiale->getKey());

        $this->assertEqualsCanonicalizing([$rc1->getKey(), $rc2->getKey()], $resultat);
        $this->assertNotContains($rcAutreFiliale->getKey(), $resultat);
        $this->assertNotContains($commercial->getKey(), $resultat);
    }

    public function test_responsables_commerciaux_de_filiale_exclut_les_inactifs(): void
    {
        $actif = $this->creerAvecRole('responsable_commercial');
        $inactif = $this->creerAvecRole('responsable_commercial');
        $inactif->update(['actif' => false]);

        $resultat = $this->service->responsablesCommerciauxDeFiliale($this->filiale->getKey());

        $this->assertSame([$actif->getKey()], $resultat);
    }

    public function test_directeur_general_de_filiale_rend_le_dg_filiale(): void
    {
        $dg = $this->creerAvecRole('dg_filiale');
        $rc = $this->creerAvecRole('responsable_commercial');

        $resultat = $this->service->directeurGeneralDeFiliale($this->filiale->getKey());

        $this->assertSame([$dg->getKey()], $resultat);
        $this->assertNotContains($rc->getKey(), $resultat);
    }

    /**
     * ADR-L7-02 — REGLE DE BORD : admin_groupe n'est JAMAIS destinataire,
     * meme s'il cumule le role dg_filiale (RolesCumules).
     */
    public function test_admin_groupe_nest_jamais_destinataire_meme_cumule_avec_dg_filiale(): void
    {
        $cumule = $this->creerAvecRole('dg_filiale');
        $cumule->assignRole('admin_groupe');

        $resultat = $this->service->directeurGeneralDeFiliale($this->filiale->getKey());

        $this->assertSame([], $resultat);
    }

    /**
     * ADR-L7-02 — REGLE DE BORD : dirigeant_groupe n'est destinataire
     * d'AUCUN type, meme cumule avec un role commercial.
     */
    public function test_dirigeant_groupe_nest_jamais_destinataire_meme_cumule_avec_responsable_commercial(): void
    {
        $cumule = $this->creerAvecRole('responsable_commercial');
        $cumule->assignRole('dirigeant_groupe');

        $resultat = $this->service->responsablesCommerciauxDeFiliale($this->filiale->getKey());

        $this->assertSame([], $resultat);
    }

    private function creerAvecRole(string $role, ?Filiale $filiale = null): Utilisateur
    {
        $utilisateur = Utilisateur::factory()->create(['filiale_id' => ($filiale ?? $this->filiale)->getKey()]);
        $utilisateur->assignRole($role);

        return $utilisateur;
    }
}
