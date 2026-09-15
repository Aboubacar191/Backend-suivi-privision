<?php

namespace Modules\Core\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Modules\Core\Models\Utilisateur;
use Modules\Core\Services\ActivationModule;
use Symfony\Component\HttpFoundation\Response;

/**
 * ARCHI-L1 § filtres_cumules.filtre_1_module_actif — RGL1-02, CA-18, EC-04.
 *
 * docs/lots.md annoncait ce middleware des L0, il n'a jamais ete livre
 * (app/Http ne contenait que Controller.php). Alias 'module', applique au
 * GROUPE DE ROUTES d'un module (ex. 'module:pilotage'), toujours EN PREMIER
 * des trois filtres cumules (avant contexte.filiale et les Policies).
 *
 * 404 et JAMAIS 403 quand le module est inactif ou que la ligne
 * core.module_filiale est absente : deux produits sont vendus separement,
 * un 403 revelerait qu'un module existe mais n'est pas vendu a cette
 * filiale (oracle de licence, OWASP A01).
 *
 * Ce filtre n'a pas besoin du perimetre resolu : il determine la « filiale
 * du contexte » AVANT contexte.filiale, par une resolution volontairement
 * minimale — elle ne valide RIEN contre le perimetre (ce n'est pas son
 * role), elle cherche seulement UNE filiale pour interroger
 * core.module_filiale. Role mono-filiale : sa propre filiale. Role
 * multi-filiale : X-Filiale-Id, sans lequel aucune filiale unique n'est
 * determinable — absence de resolution vaut alors 404 (etat le plus sur,
 * coherent avec RGL1-02 : « une ligne absente vaut inactive »).
 */
class ModuleActif
{
    public function __construct(private readonly ActivationModule $activationModule) {}

    public function handle(Request $request, Closure $next, string $module): Response
    {
        $filialeId = $this->resoudreFilialeDuContexte($request);

        if ($filialeId === null || ! $this->activationModule->estActif($filialeId, $module)) {
            abort(404);
        }

        return $next($request);
    }

    private function resoudreFilialeDuContexte(Request $request): ?int
    {
        $enTete = $request->header('X-Filiale-Id');

        if ($enTete !== null && ctype_digit((string) $enTete)) {
            return (int) $enTete;
        }

        $utilisateur = $request->user();

        if ($utilisateur instanceof Utilisateur) {
            return $utilisateur->filiale_id;
        }

        return null;
    }
}
