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
     * API-L7 parameters.FilialeContexte.
     *
     * M-05 (audit Pilotage du 2026-12-10) : cette methode relisait l'en-tete
     * brut sans tenir compte du role de l'appelant, alors que
     * Modules\Core\Http\Middleware\ContexteFiliale ('contexte.filiale',
     * applique juste avant tout controleur) a DEJA tranche sa portee —
     * regle 1 (CA-16) : pour un role MONO-filiale, l'en-tete est ignore
     * « meme forge » ; regle 5 : pour un role multi-filiale porteur d'un
     * en-tete valide, filialesAutorisees() est DEJA retrecie a cette seule
     * filiale. On ne relit donc plus jamais l'en-tete en aveugle : on ne le
     * retient que s'il figure dans le perimetre QUE ce middleware a deja
     * autorise — ce qui, pour un role mono-filiale, revient a l'ignorer
     * puisque ce perimetre n'y contient jamais que sa propre filiale.
     */
    protected function filialeDuContexte(Request $request, Utilisateur $utilisateur): int
    {
        $enTete = $request->header('X-Filiale-Id');

        if ($enTete !== null && ctype_digit((string) $enTete)) {
            $filialeId = (int) $enTete;

            if (in_array($filialeId, $utilisateur->filialesAutorisees(), true)) {
                return $filialeId;
            }
        }

        return (int) $utilisateur->filiale_id;
    }
}
