<?php

namespace Modules\Core\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Modules\Core\Models\Utilisateur;
use Modules\Core\Services\ActivationModule;
use Symfony\Component\HttpFoundation\Response;

/**
 * BUG-L7-04 (docs/decisions.md, 22/10/2026) — alias 'module.repli_perimetre',
 * RESERVE EXCLUSIVEMENT a GET /suivi/indicateurs et GET /suivi/indicateurs/
 * evolution-mensuelle (routes/api.php, CTRL = 2 routes, meme discipline que
 * Modules\Core\Http\Middleware\ModuleActifSurLePerimetre). Les quatre autres
 * routes du meme groupe suivi (commercial, commercial/frequence-activites,
 * commercial/fiche, equipe) restent SOUS 'module:suivi', INCHANGEES : ce
 * sont des routes a sujet unique, pas des filtres de perimetre, un repli
 * perimetre-entier n'aurait aucun sens semantique sur elles.
 *
 * BESOIN HYBRIDE que ni Modules\Core\Http\Middleware\ModuleActif (exige une
 * filiale UNIQUE resolue, 404 immediat sinon — RGL1-02) ni
 * ModuleActifSurLePerimetre (ignore TOUJOURS X-Filiale-Id et le filiale_id
 * propre, ne consulte QUE perimetreDeSupervision(), ADR-L7-11) ne couvrent
 * seul. Un dirigeant_groupe (compte multi-filiale, filiale_id NULL) sans
 * X-Filiale-Id etait rejete en 404 par ModuleActif AVANT MEME D'ATTEINDRE
 * Modules\Suivi\Http\Controllers\TableauDeBordController::indicateurs()/
 * evolutionMensuelle(), alors que ces deux methodes savent DEJA agreger sur
 * tout le perimetre via Utilisateur::perimetreCommercial() quand aucune
 * filiale n'est demandee — la logique metier du repli perimetre-entier
 * existe et fonctionne, seul ce gate l'empechait d'etre atteinte.
 *
 * NI ModuleActif NI ModuleActifSurLePerimetre NE SONT MODIFIES (les deux
 * restent geles tels quels, CTRL-L7-A pour le second) : nouveau fichier
 * dedie, aucune des deux classes existantes n'est touchee ni etendue.
 *
 * DEUX BRANCHES, TROIS CONSEQUENCES DE SECURITE (404 et JAMAIS 403 dans les
 * trois cas d'echec — deux produits vendus separement, un 403 revelerait
 * qu'un module existe mais n'est pas vendu a cette filiale, OWASP A01) :
 *   1. une filiale EST resolue (en-tete X-Filiale-Id valide, ou a defaut
 *      filiale_id propre d'un role mono-filiale) : MEME resolution et MEME
 *      controle que ModuleActif (ActivationModule::estActif() sur CETTE
 *      filiale) — comportement STRICTEMENT INCHANGE pour un role
 *      mono-filiale (commercial, responsable_commercial, dg_filiale) et pour
 *      tout appel qui fournit deja X-Filiale-Id ;
 *   2. AUCUNE filiale resolue (role multi-filiale sans en-tete) : repli sur
 *      Utilisateur::perimetreDeSupervision() — VIDE (role qui n'est pas
 *      dirigeant_groupe, ou dirigeant_groupe sans aucune ligne
 *      core_perimetre_supervision) -> 404 ; non vide mais le module n'est
 *      actif sur AUCUNE de ses filiales (ActivationModule::filialesActives())
 *      -> 404 ; actif sur AU MOINS UNE -> passage, le controleur agregera
 *      alors sur Utilisateur::perimetreCommercial() (sur-ensemble de
 *      perimetreDeSupervision(), deja le perimetre reellement interroge).
 */
class ModuleActifAvecRepliSurPerimetre
{
    public function __construct(private readonly ActivationModule $activationModule) {}

    public function handle(Request $request, Closure $next, string $module): Response
    {
        $filialeId = $this->resoudreFilialeDuContexte($request);

        if ($filialeId !== null) {
            if (! $this->activationModule->estActif($filialeId, $module)) {
                abort(404);
            }

            return $next($request);
        }

        $utilisateur = $request->user();

        if (! $utilisateur instanceof Utilisateur) {
            abort(404);
        }

        $perimetre = $utilisateur->perimetreDeSupervision();

        if ($perimetre === []) {
            abort(404);
        }

        if ($this->activationModule->filialesActives($perimetre, $module) === []) {
            abort(404);
        }

        return $next($request);
    }

    /**
     * MEME resolution MINIMALE que Modules\Core\Http\Middleware\ModuleActif
     * (dupliquee ici plutot que partagee, les deux classes restant
     * independantes et gelees chacune de leur cote) : X-Filiale-Id d'abord,
     * a defaut la propre filiale_id de l'appelant. Ne valide RIEN contre le
     * perimetre (ce n'est pas son role, exactement comme ModuleActif) —
     * ContexteFiliale, place APRES ce middleware, retrecit ou refuse selon
     * ses cinq regles (ADR-L1-03).
     */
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
