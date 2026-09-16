<?php

namespace Tests\Feature\Core;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Core\Models\Utilisateur;
use Modules\Core\Policies\Concerns\RolesCumules;
use Tests\Support\CreeLesRoles;
use Tests\TestCase;

/**
 * ARCHI-L2 § ADR-L2-02, conventions.strategie_tests.test_du_composeur —
 * propriete (iii) : « RolesCumules::unAuMoins est un OU qui court-circuite
 * sur true, JAMAIS sur false. Avec deux roles dont le premier refuse et le
 * second accorde, il rend true, ET le resultat est IDENTIQUE quel que soit
 * l'ordre rendu par getRoleNames(). L'ordre des roles ne doit jamais
 * changer une decision. » Porte sur le composeur LUI-MEME, independamment
 * de toute Policy.
 */
class RolesCumulesComposeurTest extends TestCase
{
    use CreeLesRoles;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->creeLesRoles();
    }

    public function test_un_role_qui_accorde_suffit_meme_si_un_autre_refuse(): void
    {
        $utilisateur = Utilisateur::factory()->create();
        $utilisateur->assignRole(['commercial', 'dg_filiale']);

        // 'commercial' refuse (predicat retourne false), 'dg_filiale' accorde.
        $resultat = RolesCumules::unAuMoins($utilisateur, fn (string $role): bool => match ($role) {
            'dg_filiale' => true,
            default => false,
        });

        $this->assertTrue($resultat, 'Un role qui accorde doit suffire, quel que soit le nombre de roles qui refusent.');
    }

    public function test_le_resultat_ne_depend_pas_de_lordre_des_roles(): void
    {
        $premier = Utilisateur::factory()->create();
        $premier->assignRole(['commercial', 'dg_filiale']);

        $second = Utilisateur::factory()->create();
        $second->assignRole(['dg_filiale', 'commercial']);

        $predicat = fn (string $role): bool => match ($role) {
            'dg_filiale' => true,
            default => false,
        };

        $this->assertSame(
            RolesCumules::unAuMoins($premier, $predicat),
            RolesCumules::unAuMoins($second, $predicat),
            "L'ordre d'assignation des roles ne doit jamais changer la decision."
        );
    }

    public function test_aucun_role_ne_satisfaisant_rien_rend_false(): void
    {
        $utilisateur = Utilisateur::factory()->create();
        $utilisateur->assignRole(['commercial']);

        $resultat = RolesCumules::unAuMoins($utilisateur, fn (string $role): bool => false);

        $this->assertFalse($resultat);
    }

    public function test_un_compte_sans_role_rend_toujours_false(): void
    {
        $utilisateur = Utilisateur::factory()->create();

        $resultat = RolesCumules::unAuMoins($utilisateur, fn (string $role): bool => true);

        $this->assertFalse($resultat, 'Un compte sans role ne satisfait jamais rien (boucle vide -> false).');
    }
}
