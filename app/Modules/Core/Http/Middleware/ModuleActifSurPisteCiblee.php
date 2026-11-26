<?php

namespace Modules\Core\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Modules\Core\Models\Piste;
use Modules\Core\Models\Scopes\FiltragePerimetreFiliale;
use Modules\Core\Services\ActivationModule;
use Symfony\Component\HttpFoundation\Response;

/**
 * Correctif audit-UX F-12 — alias 'module.piste_ciblee', RESERVE
 * EXCLUSIVEMENT a GET/POST /suivi/pistes/{id}/commentaires-supervision
 * (routes/api.php), MEME DISCIPLINE que
 * Modules\Core\Http\Middleware\ModuleActifAvecRepliSurPerimetre (BUG-L7-04) :
 * NI Modules\Core\Http\Middleware\ModuleActif NI
 * ModuleActifAvecRepliSurPerimetre NE SONT MODIFIES, nouveau fichier dedie.
 *
 * Ni le filiale_id propre de l'appelant (NULL pour un compte groupe —
 * ModuleActif rejette alors tout appel sans X-Filiale-Id, EXACTEMENT le
 * defaut mesure par l'audit : dirigeant_groupe bloque en 404 bien que son
 * compte et ses droits soient corrects) ni un repli perimetre-entier
 * (ModuleActifAvecRepliSurPerimetre — « un repli perimetre-entier n'aurait
 * aucun sens semantique » sur une route a SUJET UNIQUE, cf son propre
 * docblock) ne convient ici : cette route cible UNE piste precise, deja
 * identifiee par {id}. La seule filiale pertinente pour interroger
 * core_module_filiale est donc celle de CETTE piste — jamais celle, non
 * pertinente ici, de l'appelant.
 *
 * SEULE DEROGATION au Global Scope de filiale pour cette capacite (meme
 * raison et meme patron que Modules\Core\Services\PortefeuillePistes,
 * correctif audit-UX F-11) : ce filtre ne verifie QUE la licence du module
 * sur la filiale DE LA RESSOURCE, jamais le perimetre de l'appelant — EXACT
 * meme separation des roles que ModuleActif/ModuleActifAvecRepliSurPerimetre
 * ci-dessus (« ce filtre n'a pas besoin du perimetre resolu, ce n'est pas
 * son role »). Resoudre avec le Global Scope ACTIF ferait disparaitre une
 * piste hors perimetre en 404 SILENCIEUX ICI MEME, avant meme d'atteindre le
 * findOrFail() du controleur — qui, lui, est couvert par la journalisation
 * du Global Scope (Modules\Core\Services\JournalAudit::
 * journaliserSiRefusDeFiltragePerimetre(), correctif audit-UX F-04). Laisser
 * le refus de perimetre se produire PLUS LOIN (controleur, puis Policy)
 * prolonge cette journalisation au lieu de la court-circuiter.
 *
 * X-Filiale-Id n'est jamais consulte ici : Modules\Core\Http\Middleware\
 * ContexteFiliale (place juste apres, meme groupe) reste l'UNIQUE point qui
 * l'interprete pour cette route — aucune duplication de la regle 4
 * (refus hors perimetre, CA-17).
 */
class ModuleActifSurPisteCiblee
{
    public function __construct(private readonly ActivationModule $activationModule) {}

    public function handle(Request $request, Closure $next, string $module): Response
    {
        // ->whereNumber('id') sur les deux routes porteuses (routes/api.php)
        // garantit deja un {id} numerique avant que ce middleware ne
        // s'execute : aucune revalidation de forme a faire ici.
        $piste = Piste::query()
            ->withoutGlobalScope(FiltragePerimetreFiliale::class)
            ->find((int) $request->route('id'));

        if ($piste === null || ! $this->activationModule->estActif($piste->filiale_id, $module)) {
            abort(404);
        }

        return $next($request);
    }
}
