<?php

namespace Tests\Feature\Suivi;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Core\Contracts\FournisseurComptesDetenus;
use Modules\Core\Contracts\FournisseurCouvertureDecisionnelle;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Groupe;
use Modules\Core\Models\ModuleFiliale;
use Modules\Core\Models\Piste;
use Modules\Core\Models\Tiers;
use Modules\Core\Models\Utilisateur;
use Modules\Suivi\Models\AffectationCompte;
use Modules\Suivi\Services\ComptesDetenus;
use Modules\Suivi\Services\SpectreDecisionProvider;
use Tests\TestCase;

/**
 * ARCHI-L3 § ADR-L3-02, ADR-L3-07 — les DEUX contrats d'interface que suivi
 * apporte a core : la liaison reelle REMPLACE le repli des que suivi est
 * charge (SuiviServiceProvider::register()).
 */
class ContratsDinterfaceTest extends TestCase
{
    use RefreshDatabase;

    public function test_le_container_resout_limplementation_reelle_de_fournisseurcomptesdetenus(): void
    {
        $this->assertInstanceOf(ComptesDetenus::class, app(FournisseurComptesDetenus::class));
    }

    public function test_le_container_resout_limplementation_reelle_de_fournisseurcouverturedecisionnelle(): void
    {
        $this->assertInstanceOf(SpectreDecisionProvider::class, app(FournisseurCouvertureDecisionnelle::class));
    }

    /**
     * ADR-L3-07 point 2 — SEULE derogation au Global Scope de tout le
     * module suivi : le comptage administratif traverse la frontiere de
     * filiale, mais NE REND QU'UN ENTIER.
     */
    public function test_comptesdetenus_compte_hors_perimetre_de_lappelant(): void
    {
        $groupe = Groupe::factory()->create();
        $filialeA = Filiale::factory()->for($groupe)->create();
        $filialeB = Filiale::factory()->for($groupe)->create();

        $commercial = Utilisateur::factory()->create(['filiale_id' => $filialeB->getKey()]);
        $tiers = Tiers::factory()->create(['filiale_id' => $filialeB->getKey()]);

        AffectationCompte::factory()->create([
            'filiale_id' => $filialeB->getKey(),
            'tiers_id' => $tiers->getKey(),
            'commercial_id' => $commercial->getKey(),
            'statut' => 'affectee',
        ]);

        // Contexte : un ADMIN DE LA FILIALE A (perimetreCommercial() = []
        // pour un compte admin_groupe sans supervision) authentifie —
        // AffectationCompte::query() SANS Auth::user() defini (contexte
        // console) ne filtrerait deja pas, donc on prouve la derogation en
        // s'authentifiant explicitement comme un utilisateur de la filiale
        // A, hors de tout perimetre sur B.
        $admin = Utilisateur::factory()->create(['filiale_id' => $filialeA->getKey()]);
        $this->actingAs($admin);

        $compte = app(FournisseurComptesDetenus::class)->comptesDetenusPar($commercial->getKey());

        $this->assertSame(1, $compte, 'La derogation compte hors du perimetre de FILIALE A de l\'appelant (RG-23).');
    }

    /**
     * ADR-L3-02 — null si le module suivi n'est pas ACTIF pour la filiale de
     * la piste : trois causes distinctes (absent/inactif/indefini) rendent
     * volontairement le meme null.
     */
    public function test_couverturedecisionnelle_rend_null_si_le_module_est_inactif(): void
    {
        $groupe = Groupe::factory()->create();
        $filiale = Filiale::factory()->for($groupe)->create();
        $tiers = Tiers::factory()->create(['filiale_id' => $filiale->getKey()]);
        $porteur = Utilisateur::factory()->create(['filiale_id' => $filiale->getKey()]);
        $piste = Piste::factory()->create(['filiale_id' => $filiale->getKey(), 'tiers_id' => $tiers->getKey(), 'porteur_id' => $porteur->getKey()]);

        ModuleFiliale::query()->create(['filiale_id' => $filiale->getKey(), 'module' => 'suivi', 'actif' => false]);

        $this->assertNull(app(FournisseurCouvertureDecisionnelle::class)->pourPiste($piste->getKey()));
    }

    public function test_couverturedecisionnelle_rend_null_pour_une_piste_inexistante(): void
    {
        $this->assertNull(app(FournisseurCouvertureDecisionnelle::class)->pourPiste(999_999));
    }
}
