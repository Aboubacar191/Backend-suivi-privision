<?php

namespace Modules\Core\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\Request;
use Modules\Core\Http\Controllers\Concerns\ReponsePaginee;
use Modules\Core\Http\Controllers\Concerns\TraduitConflitsBaseDeDonnees;
use Modules\Core\Models\Utilisateur;

/**
 * Socle commun aux controleurs du module core (mission S4c). Un controleur
 * concret RECOIT, DELEGUE a un Service, RENVOIE une Resource (CLAUDE.md § 2) :
 * aucune regle de gestion n'est ecrite ici ni dans une sous-classe.
 */
abstract class ControllerAbstrait extends Controller
{
    use AuthorizesRequests;
    use ReponsePaginee;
    use TraduitConflitsBaseDeDonnees;

    protected function utilisateurCourant(Request $request): Utilisateur
    {
        /** @var Utilisateur $utilisateur */
        $utilisateur = $request->user();

        return $utilisateur;
    }
}
