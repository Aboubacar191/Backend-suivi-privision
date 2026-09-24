<?php

namespace Modules\Pilotage\Policies;

use Modules\Core\Models\Utilisateur;
use Modules\Core\Policies\Concerns\RolesCumules;

/**
 * ARCHI-L7 § structure_des_services_de_L7 (pilotage), x-exports — meme
 * patron que Modules\Suivi\Policies\ExportPolicy : enregistree sur la classe
 * de SERVICE Modules\Pilotage\Services\ExportPilotage.
 *
 * SEULE pipeline() EST PORTEE ICI. cascade() et suivi-mensuel() AUTORISENT
 * PAR DELEGATION AU JEU ($this->authorize('view', $jeu) dans
 * Modules\Pilotage\Http\Controllers\ExportController), EXACTEMENT comme
 * Modules\Pilotage\Http\Controllers\CascadeController et
 * SuiviPeriodeController (ADR-L6-09) : le jeu est resolu AVANT toute
 * lecture, la Policy existante Modules\Pilotage\Policies\JeuHypothesesPolicy
 * tranche, endpoints_de_L7_sans_policy reste a zero SANS dupliquer une regle
 * de droit deja ecrite.
 *
 * pipeline() RECOPIE A LA LETTRE Modules\Pilotage\Policies\
 * EntreePipelinePolicy::viewAny() (docs/securite-droits.md ligne 129, ET-06)
 * : tous les roles commerciaux. Un compte SANS AUCUN role commercial est le
 * seul cas negatif possible, prouve par
 * tests/Feature/Pilotage/ExportsHttpTest.php.
 */
class ExportPolicy
{
    public function pipeline(Utilisateur $utilisateur): bool
    {
        return RolesCumules::unAuMoins($utilisateur, fn (string $role): bool => match ($role) {
            'commercial', 'responsable_commercial', 'dg_filiale', 'dirigeant_groupe', 'admin_groupe' => true,
            default => false,
        });
    }
}
