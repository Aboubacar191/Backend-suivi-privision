<?php

namespace Modules\Core\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Modules\Core\Models\Utilisateur;
use Modules\Core\Services\ActivationModule;
use Symfony\Component\HttpFoundation\Response;

/**
 * ARCHI-L7-ADDENDUM, ADR-L7-11 (decision, option C) — RGL1-02, CA-18,
 * EF-12.3, EF-P8.4. Alias 'module.consolide', applique UNIQUEMENT aux DEUX
 * groupes de routes de consolidation (GET /suivi/tableaux-de-bord/groupe et
 * GET /pilotage/previsions/groupe — CTRL-L7-B2/B3, chiffre a 2). Toujours EN
 * PREMIER des trois filtres cumules, comme Modules\Core\Http\Middleware\
 * ModuleActif qu'il ne remplace pas et qu'il ne modifie pas (empreinte
 * SHA-256 gelee, CTRL-L7-A).
 *
 * CABLAGE MULTI-FILIALE de la MEME regle d'activation que ModuleActif
 * (Modules\Core\Services\ActivationModule, exemplaire UNIQUE de la regle,
 * standards.ou_vit_la_regle_d_activation_d_un_module) : 404 tant que le
 * module n'est actif sur AUCUNE filiale de perimetreDeSupervision().
 *
 * NE LIT JAMAIS filialesAutorisees() NI perimetreCommercial() NI
 * X-Filiale-Id (CTRL-L7-C = 0, invariant de non-contamination ADR-L1-11) :
 * seule perimetreDeSupervision() est consultee, exactement l'ensemble que la
 * branche dirigeant_groupe de toute Policy commerciale peut lire. Un compte
 * qui ne porte pas dirigeant_groupe recoit donc perimetreDeSupervision() = []
 * et 404, AVANT meme d'atteindre la Policy (admin_groupe, dg_filiale,
 * responsable_commercial et commercial compris).
 *
 * NE STOCKE RIEN DANS LA REQUETE (standards.perimetre_de_consolidation,
 * interdit (3)) : le middleware s'execute AVANT contexte.filiale ; une
 * liste figee ici echapperait au retrecissement de sa regle 5 et
 * elargirait donc l'acces. Modules\Core\Services\PerimetreDeConsolidation,
 * appele APRES la chaine de middlewares par le service de consolidation,
 * relit perimetreDeSupervision() et herite ainsi automatiquement de tout
 * retrecissement fait par ContexteFiliale.
 *
 * QUATRE BRANCHES, QUATRE CONSEQUENCES DE SECURITE DIFFERENTES (couverture
 * 100 % lignes ET branches exigee, ce n'est pas un service de calcul) :
 *   1. utilisateur non conforme (garde defensif) -> 404 ;
 *   2. perimetre de supervision VIDE -> 404 (ce_que_404_protege_exactement :
 *      le filtre ne peut pas verifier l'activation sur un ensemble vide, et
 *      laisser passer rendrait visible une route d'un produit non vendu) ;
 *   3. aucune filiale du perimetre n'a le module actif -> 404 ;
 *   4. au moins une filiale active -> passage.
 */
class ModuleActifSurLePerimetre
{
    public function __construct(private readonly ActivationModule $activationModule) {}

    public function handle(Request $request, Closure $next, string $module): Response
    {
        $utilisateur = $request->user();

        if (! $utilisateur instanceof Utilisateur) {
            abort(404);
        }

        $perimetre = $utilisateur->perimetreDeSupervision();

        if ($perimetre === []) {
            abort(404);
        }

        $actives = $this->activationModule->filialesActives($perimetre, $module);

        if ($actives === []) {
            abort(404);
        }

        return $next($request);
    }
}
