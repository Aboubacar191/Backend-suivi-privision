<?php

namespace Modules\Core\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Modules\Core\Exceptions\AccesHorsPerimetre;
use Modules\Core\Exceptions\EnTeteFilialeInvalide;
use Modules\Core\Models\Utilisateur;
use Modules\Core\Policies\Concerns\RolesCumules;
use Modules\Core\Policies\Concerns\VerifiePerimetre;
use Symfony\Component\HttpFoundation\Response;

/**
 * ARCHI-L1 § filtres_cumules.filtre_2_perimetre — RGL1-03, CA-14 a CA-17.
 * Alias 'contexte.filiale', place juste apres auth:sanctum sur tout le
 * groupe /api/v1 (deuxieme des trois filtres cumules).
 *
 * Resolution de X-Filiale-Id (5 regles, dans l'ordre) :
 *   1. role mono-filiale : en-tete IGNORE, sans exception (CA-16) ;
 *   2. role multi-filiale, en-tete ABSENT : contexte = tout le perimetre ;
 *   3. role multi-filiale, en-tete non entier : 422 ;
 *   4. role multi-filiale, en-tete hors perimetre (ou filiale inexistante,
 *      indiscernable a dessein) : 403 + journalisation (CA-17) ;
 *   5. role multi-filiale, en-tete dans le perimetre : le contexte se
 *      REDUIT a cette seule filiale — jamais un elargissement.
 */
class ContexteFiliale
{
    /** @var list<string> */
    private const ROLES_MULTI_FILIALE = ['dirigeant_groupe', 'admin_groupe'];

    public function handle(Request $request, Closure $next): Response
    {
        $utilisateur = $request->user();

        // Garde defensif : ce middleware suit auth:sanctum dans le groupe de
        // routes, il ne doit normalement jamais voir un utilisateur non
        // resolu. S'il en voit un, il n'a rien a restreindre lui-meme —
        // laisse le garde amont avoir deja rejete la requete.
        if (! $utilisateur instanceof Utilisateur) {
            return $next($request);
        }

        $enTete = $request->header('X-Filiale-Id');

        if (! RolesCumules::unRoleParmi($utilisateur, self::ROLES_MULTI_FILIALE)) {
            // Regle 1 (CA-16) : ignore purement et simplement, meme forge.
            return $next($request);
        }

        if ($enTete === null) {
            // Regle 2 : contexte = filialesAutorisees() au complet, deja le
            // comportement par defaut du Global Scope.
            return $next($request);
        }

        if (! ctype_digit((string) $enTete)) {
            // Regle 3.
            throw new EnTeteFilialeInvalide;
        }

        $filialeId = (int) $enTete;

        if (! VerifiePerimetre::dansLePerimetre($utilisateur, $filialeId, 'contexte_filiale', $filialeId)) {
            // Regle 4 (CA-17) : la journalisation est deja faite par
            // VerifiePerimetre::dansLePerimetre() avant de rendre false.
            throw new AccesHorsPerimetre;
        }

        // Regle 5 : retrecissement volontaire, en memoire, pour la duree de
        // cette requete HTTP (ADR-L1-03).
        $utilisateur->restreindreFilialesAutoriseesA($filialeId);

        return $next($request);
    }
}
