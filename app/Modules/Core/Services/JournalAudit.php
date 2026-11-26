<?php

namespace Modules\Core\Services;

use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Modules\Core\Models\Concerns\AppartientAFiliale;
use Modules\Core\Models\JournalAudit as JournalAuditModele;
use Modules\Core\Models\Scopes\FiltragePerimetreFiliale;

/**
 * ARCHI-L1 § filtres_cumules.filtre_2_perimetre.journalisation_du_refus.
 *
 * Point d'ecriture UNIQUE de core_journal_audit. Les Policies ne l'appellent
 * pas a la main : elles passent par
 * Modules\Core\Policies\Concerns\VerifiePerimetre::dansLePerimetre(), qui
 * appelle refusPerimetre() puis rend false. Le middleware
 * Modules\Core\Http\Middleware\ContexteFiliale fait de meme pour un
 * X-Filiale-Id force.
 *
 * ECRITURE SYNCHRONE, hors transaction metier (ET-06) : un refus doit etre
 * journalise meme si l'operation qui l'a declenche ne va pas plus loin.
 * NON BLOQUANT (ARCHI-L1, contrat gele) : un echec d'ecriture du journal ne
 * doit jamais faire echouer la reponse HTTP.
 *
 * BUG-L1-01 (QA-L1, iteration 1) — DECISION SUR LE CATCH, ecrite ici parce
 * qu'un journal de securite qui echoue en silence est pire que pas de
 * journal du tout : on lui fait confiance a tort. Les DEUX points d'appel
 * qui violaient chk_journal_audit_objet (ModuleFilialePolicy::view,
 * ReferentielControllerAbstrait::resoudreFilialeCible) ont ete corriges a la
 * source : ce n'est plus l'INSERT qui doit absorber une erreur
 * d'argument evitable. Le catch qui restait ici (Throwable nu) masquait donc
 * indistinctement deux familles d'erreurs tres differentes : une panne
 * d'infrastructure (base injoignable, disque plein — ARCHI-L1 dit de ne pas
 * bloquer la reponse HTTP pour ca) ET une erreur de programmation (mauvais
 * type d'argument, contrainte violee par un futur appelant qui aurait oublie
 * la lecon de BUG-L1-01) — cette derniere ne doit PLUS jamais disparaitre
 * sans bruit.
 * Le catch est donc RESTREINT a Illuminate\Database\QueryException (la seule
 * classe que leve reellement un INSERT qui echoue cote SGBD : contrainte,
 * connexion perdue, deadlock...). Tout le reste (TypeError,
 * ArgumentCountError, bug de code) N'EST PLUS INTERCEPTE ICI et remonte
 * normalement — il doit casser une suite de tests, jamais se reduire a une
 * ligne de log qu'on ne relit jamais. Le log passe en `critical` (au lieu de
 * `error`) : une ligne de journal de SECURITE qui manque merite le niveau
 * d'alerte le plus visible de la pile de supervision, pas un niveau
 * confondu avec les erreurs applicatives courantes.
 */
class JournalAudit
{
    /**
     * RGL1-03, CA-14, CA-17 — refus d'acces par perimetre.
     *
     * Signature FIXEE par ARCHI-L1 (contrat gele) : (?int, ?int, string,
     * ?int, string). Le detail route/methode exige par le contenu documente
     * de la table est ajoute ICI, en lisant le contexte HTTP courant quand
     * il existe (jamais en contexte console) — ce service reste le SEUL
     * endroit de tout core a le faire, pour tenir « un seul endroit a ne pas
     * oublier ».
     */
    public function refusPerimetre(
        ?int $utilisateurId,
        ?int $filialeVisee,
        string $objetType,
        ?int $objetId,
        string $ip,
    ): void {
        $this->enregistrer(
            utilisateurId: $utilisateurId,
            action: 'refus_perimetre',
            objetType: $objetType,
            objetId: $objetId,
            avant: null,
            apres: [
                'filiale_visee' => $filialeVisee,
                'route' => $this->routeCourante(),
                'methode' => $this->methodeCourante(),
            ],
            ip: $ip,
        );
    }

    /**
     * Ecriture generale, utilisee par les autres services (connexion,
     * echec_connexion, deconnexion, desactivation_utilisateur,
     * modification_perimetre, activation_module — ARCHI-L1 § modele_donnees
     * « core_journal_audit »).
     *
     * @param  array<string, mixed>|null  $avant
     * @param  array<string, mixed>|null  $apres
     */
    public function enregistrer(
        ?int $utilisateurId,
        string $action,
        ?string $objetType,
        ?int $objetId,
        ?array $avant,
        ?array $apres,
        ?string $ip,
    ): void {
        try {
            JournalAuditModele::query()->create([
                'utilisateur_id' => $utilisateurId,
                'action' => $action,
                'objet_type' => $objetType,
                'objet_id' => $objetId,
                'avant' => $avant,
                'apres' => $apres,
                // ip inet PostgreSQL : une chaine vide n'est pas une adresse
                // valide, elle doit devenir NULL (contexte console).
                'ip' => $ip === null || $ip === '' ? null : $ip,
            ]);
        } catch (QueryException $exception) {
            // Non bloquant (ARCHI-L1) : le 403/reponse part quand meme, une
            // panne SGBD sur le journal ne doit jamais devenir un deni de
            // service. Catch VOLONTAIREMENT etroit (QueryException, pas
            // Throwable) : voir la decision documentee sur la classe.
            // Niveau `critical`, pas `error` : la perte d'une trace de
            // securite doit etre visible au meme niveau qu'une panne, pas
            // noyee parmi les erreurs applicatives courantes.
            Log::critical('journal_audit : echec d\'ecriture (panne SGBD, reponse HTTP non bloquee)', [
                'action' => $action,
                'objet_type' => $objetType,
                'objet_id' => $objetId,
                'exception' => $exception->getMessage(),
            ]);
        }
    }

    /**
     * Correctif audit-UX F-04 — un refus d'acces inter-filiale par le Global
     * Scope Modules\Core\Models\Scopes\FiltragePerimetreFiliale se traduit
     * par une ModelNotFoundException ORDINAIRE (la ligne est simplement
     * absente du jeu de resultats scope) : il ne passe par AUCUN des points
     * d'ecriture ci-dessus (ni VerifiePerimetre::dansLePerimetre() — refus
     * EXPLICITE d'une Policy -, ni ContexteFiliale — X-Filiale-Id force).
     * docs/securite-droits.md § 4 promet pourtant qu'« un acces refuse par
     * perimetre est journalise » SANS distinguer la voie (403 explicite ou
     * 404 par Global Scope) — et dette-bugs.md::BUG-L4-15 mesure que la voie
     * 404-par-Global-Scope est la PLUS frequente (6 chemins sur 9 mesures).
     *
     * Point d'entree UNIQUE (bootstrap/app.php, renderer
     * Symfony\...\NotFoundHttpException) : AUCUN des ~70 sites
     * `::query()->findOrFail()` du depot n'est modifie — c'est precisement
     * le but d'un Global Scope que son effet de bord (ici la journalisation
     * du refus qu'il vient de produire) ne depende pas de chaque site
     * d'appel. Handler::prepareException() (Laravel) conserve la
     * ModelNotFoundException d'origine comme `getPrevious()` de la
     * NotFoundHttpException qu'il construit : c'est elle qu'on recoit ici.
     *
     * AUCUN oracle ajoute : la reponse HTTP (toujours 404 RGL1-02, identique
     * que la cause soit un ID jamais existe ou une ligne hors perimetre)
     * n'est jamais influencee par cette methode, qui n'a QUE l'effet de bord
     * d'ecrire le journal quand la ligne EXISTE reellement ailleurs (sinon
     * ce n'est pas un refus de perimetre, juste une ressource absente, et il
     * n'y a rien a journaliser).
     */
    public function journaliserSiRefusDeFiltragePerimetre(?\Throwable $cause, string $ip): void
    {
        if (! $cause instanceof ModelNotFoundException) {
            return;
        }

        $utilisateur = Auth::user();
        if ($utilisateur === null) {
            return;
        }

        $modeleClasse = $cause->getModel();
        if (! class_exists($modeleClasse) || ! in_array(AppartientAFiliale::class, class_uses_recursive($modeleClasse), true)) {
            return;
        }

        foreach ($cause->getIds() as $id) {
            $ligne = $modeleClasse::query()
                ->withoutGlobalScope(FiltragePerimetreFiliale::class)
                ->whereKey($id)
                ->first();

            // Genuinement absente (jamais existe, ou supprimee) : pas un
            // refus de perimetre, rien a journaliser.
            if ($ligne === null) {
                continue;
            }

            $this->refusPerimetre(
                utilisateurId: $utilisateur->getKey(),
                filialeVisee: $ligne->getAttribute('filiale_id'),
                objetType: $modeleClasse,
                objetId: $ligne->getKey(),
                ip: $ip,
            );
        }
    }

    private function routeCourante(): ?string
    {
        if (! app()->bound('request')) {
            return null;
        }

        return request()->route()?->getName() ?? request()->path();
    }

    private function methodeCourante(): ?string
    {
        if (! app()->bound('request')) {
            return null;
        }

        return request()->method();
    }
}
