<?php

namespace Tests\Feature\Core;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Groupe;
use Modules\Core\Models\PerimetreSupervision;
use Modules\Core\Models\Utilisateur;
use Tests\Support\CreeLesRoles;
use Tests\TestCase;

/**
 * ARCHI-L1-ADDENDUM, ADR-L1-12 point (3) — « un Gate::allows() sur une
 * instance de PerimetreSupervision rend false pour TOUS les roles, y
 * compris admin_groupe. C'est ce test qui transforme « Laravel refuse par
 * defaut » d'une croyance en une mesure. »
 *
 * PerimetreSupervisionPolicy a ete SUPPRIMEE (classe morte, jamais atteinte
 * par aucune route — storage/app/qa-l1/C5-SONDE-POLICY.txt) : l'autorisation
 * reelle de core.perimetre_supervision est portee, seule, par
 * UtilisateurPolicy::voirPerimetre/gererPerimetre (voir PoliciesMatriceTest
 * et PerimetreHttpTest pour cette couverture).
 */
class PerimetreSupervisionSansPolicyTest extends TestCase
{
    use CreeLesRoles;
    use RefreshDatabase;

    public function test_gate_refuse_par_defaut_sur_perimetre_supervision_pour_tous_les_roles(): void
    {
        $this->creeLesRoles();

        $groupe = Groupe::factory()->create();
        $filiale = Filiale::factory()->for($groupe)->create();

        $admin = Utilisateur::factory()->compteGroupe()->create();
        $admin->assignRole('admin_groupe');

        $ligne = new PerimetreSupervision([
            'utilisateur_id' => $admin->getKey(),
            'filiale_id' => $filiale->getKey(),
            'attribue_par' => $admin->getKey(),
            'attribue_at' => now(),
        ]);

        foreach (['admin_groupe', 'dirigeant_groupe', 'dg_filiale', 'responsable_commercial', 'commercial'] as $role) {
            $utilisateur = Utilisateur::factory()->compteGroupe()->create();
            $utilisateur->assignRole($role);

            $this->assertFalse(
                Gate::forUser($utilisateur)->allows('view', $ligne),
                "core.perimetre_supervision doit refuser par defaut (aucune Policy) pour le role {$role}."
            );
        }
    }
}
