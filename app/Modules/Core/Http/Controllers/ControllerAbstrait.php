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

    /**
     * API-L7 parameters.FilialeContexte — MEME RESOLUTION QUE Modules\Core\
     * Http\Middleware\ModuleActif::resoudreFilialeDuContexte() (CTRL-L7-A,
     * gele, non reutilisable comme service) : X-Filiale-Id si present et
     * numerique, sinon la propre filiale de l'appelant. PAR CONSTRUCTION,
     * cette methode n'est appelee QUE sur des routes /suivi/* ou /pilotage/*
     * DEJA PASSEES SOUS 'module:<nom>' — cette resolution y a donc DEJA
     * reussi (un role multi-filiale sans en-tete y recoit 404 avant
     * d'atteindre un controleur), et le resultat ici est TOUJOURS non nul en
     * pratique sur ces groupes de routes.
     */
    protected function filialeDuContexte(Request $request, Utilisateur $utilisateur): int
    {
        $enTete = $request->header('X-Filiale-Id');

        if ($enTete !== null && ctype_digit((string) $enTete)) {
            return (int) $enTete;
        }

        return (int) $utilisateur->filiale_id;
    }
}
