<?php

namespace Modules\Suivi\Services;

use Illuminate\Support\Carbon;
use Modules\Core\Models\Activite;
use Modules\Core\Models\Devis;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Piste;
use Modules\Core\Models\Tiers;
use Modules\Core\Models\Utilisateur;
use Modules\Core\Services\EcritureExportXlsx;
use Modules\Core\Services\JournalisationExport;
use Modules\Suivi\Models\ActionSuivi;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * ARCHI-L7 § structure_des_services_de_L7 (suivi), x-exports « suivi :
 * prospects, pistes, activites, actions, devis » (EF-14.2, ET-06, ET-08,
 * ET-09, ET-02, ADR-L7-04). CINQ EXPORTS EXPLICITES, jamais une route a
 * segment variable.
 *
 * CHAQUE METHODE : (1) construit EXACTEMENT la meme requete (meme
 * cloisonnement, memes filtres) que l'ecran de liste correspondant de core
 * (CLAUDE.md § 2 — cette logique de perimetre vit ici, jamais dans le
 * controleur) ; (2) DENOMBRE APRES perimetre et filtres ; (3) refuse en 422
 * 'export_trop_volumineux' AVANT tout octet streame si le plafond est
 * depasse (Modules\Core\Services\JournalisationExport::verifierPlafond()) ;
 * (4) JOURNALISE dans core_journal_audit AVANT DE STREAMER (ET-08) ;
 * (5) construit le classeur via Modules\Core\Services\EcritureExportXlsx,
 * SEUL point d'ecriture XLSX du projet.
 *
 * AUCUNE SOURCE DE pilotage (ADR-L7-05) : les cinq exports n'ouvrent que des
 * tables de suivi et de core. AUCUN PRIX DE REVIENT NI MARGE
 * (suivi_article.prix_revient, EF-10.6) : aucune des cinq colonnes exportees
 * ne provient de suivi_article — la protection est donc structurelle
 * (colonne absente de tout export), pas un retrait conditionnel selon le
 * role, et elle est verifiee par
 * tests/Feature/Suivi/ExportsHttpTest.php::test_aucun_prix_de_revient_dans_aucun_export.
 *
 * PORTEE : LA FILIALE DE CONTEXTE SEULE (jamais un perimetre multi-filiale),
 * a la difference de GET /pistes ou GET /devis qui laissent le Global Scope
 * ouvrir tout le perimetre commercial d'un compte multi-filiale. DECISION
 * ECRITE ICI, IMPOSEE PAR LE CONTRAT PLUTOT QUE CHOISIE : le nom de fichier
 * reconstruit cote serveur porte <code_filiale_ou_groupe> (ARCHI-L7
 * standards.exports.nom_du_fichier) et aucun des huit exports n'est une
 * route de consolidation (celles-ci sont deux routes distinctes,
 * /suivi/tableaux-de-bord/groupe et /pilotage/previsions/groupe, hors
 * perimetre de x-exports) — un classeur ne peut donc designer qu'UNE
 * filiale. $filiale est celle resolue par
 * Modules\Core\Http\Controllers\ControllerAbstrait::filialeDuContexte()
 * (X-Filiale-Id si fourni, sinon la filiale de l'appelant), EXACTEMENT comme
 * GET /suivi/tableaux-de-bord/commercial et /equipe.
 */
final class ExportListe
{
    public function __construct(
        private readonly JournalisationExport $export,
        private readonly EcritureExportXlsx $ecriture,
    ) {}

    /**
     * x-exports « suivi : prospects » (EF-14.2). MEMES COLONNES ET MEMES
     * FILTRES que GET /tiers?statut=prospect (Modules\Core\Http\Controllers\
     * TiersController::index) : le Global Scope de filiale est la SEULE
     * restriction de perimetre — core_tiers n'a, comme son ecran de liste,
     * aucune restriction par titulaire au-dela de la Policy 'viewAny'
     * (Modules\Core\Policies\TiersPolicy), et l'export ne l'invente pas.
     *
     * @param  array{titulaire_id: int|null, q: string|null}  $filtres
     */
    public function prospects(Utilisateur $utilisateur, Filiale $filiale, array $filtres, ?string $ip): StreamedResponse
    {
        $requete = Tiers::query()
            ->where('statut', 'prospect')
            ->when($filtres['titulaire_id'] !== null, fn ($r) => $r->where('titulaire_id', $filtres['titulaire_id']))
            ->when($filtres['q'] !== null, fn ($r) => $r->whereRaw('lower(raison_sociale) like ?', ['%'.mb_strtolower($filtres['q']).'%']))
            ->with('titulaire');

        $total = (clone $requete)->count();

        $this->export->verifierPlafond('prospects', $total);
        $this->export->journaliser($utilisateur->getKey(), 'prospects', $filiale->getKey(), $filtres, $total, $ip);

        $lignes = $requete->orderBy('id')->get();

        return $this->ecriture->flux(
            $this->export->nomFichier('prospects', $filiale->code, Carbon::now()),
            ['id', 'code_client', 'raison_sociale', 'titulaire', 'ville', 'telephone', 'email', 'chiffre_affaires', 'effectif', 'date_creation', 'created_at'],
            $lignes->map(fn (Tiers $t): array => [
                EcritureExportXlsx::entier($t->id),
                EcritureExportXlsx::texte($t->code_client),
                EcritureExportXlsx::texte($t->raison_sociale),
                EcritureExportXlsx::texte($t->titulaire === null ? null : trim($t->titulaire->prenom.' '.$t->titulaire->nom)),
                EcritureExportXlsx::texte($t->ville),
                EcritureExportXlsx::texte($t->telephone),
                EcritureExportXlsx::texte($t->email),
                EcritureExportXlsx::entier($t->chiffre_affaires),
                EcritureExportXlsx::entier($t->effectif),
                EcritureExportXlsx::date($t->date_creation),
                EcritureExportXlsx::date($t->created_at),
            ]),
        );
    }

    /**
     * x-exports « suivi : pistes » (EF-14.2). MEMES COLONNES ET MEMES
     * FILTRES que GET /pistes (Modules\Core\Http\Controllers\
     * PisteController::index, Modules\Core\Services\ServicePiste::liste()) :
     * Piste::visiblesPar() APPLIQUE LA MEME RESTRICTION DE VISIBILITE QUE
     * L'ECRAN — un commercial n'exporte que ses pistes (porteur OU
     * co-commercial actif), un responsable celles de son equipe, dg_filiale
     * et dirigeant_groupe s'arretent au Global Scope de filiale.
     *
     * @param  array{statut: string|null, porteur_id: int|null, tiers_id: int|null, archive: bool}  $filtres
     */
    public function pistes(Utilisateur $utilisateur, Filiale $filiale, array $filtres, ?string $ip): StreamedResponse
    {
        $requete = Piste::visiblesPar($utilisateur)
            ->where('core_piste.filiale_id', $filiale->getKey())
            ->where('archive', $filtres['archive'])
            ->when($filtres['statut'] !== null, fn ($r) => $r->where('statut', $filtres['statut']))
            ->when($filtres['porteur_id'] !== null, fn ($r) => $r->where('porteur_id', $filtres['porteur_id']))
            ->when($filtres['tiers_id'] !== null, fn ($r) => $r->where('tiers_id', $filtres['tiers_id']))
            ->with(['tiers', 'porteur']);

        $total = (clone $requete)->count();

        $this->export->verifierPlafond('pistes', $total);
        $this->export->journaliser($utilisateur->getKey(), 'pistes', $filiale->getKey(), $filtres, $total, $ip);

        $lignes = $requete->orderBy('id')->get();

        return $this->ecriture->flux(
            $this->export->nomFichier('pistes', $filiale->code, Carbon::now()),
            ['id', 'tiers', 'intitule', 'budget_alloue', 'date_decision_estimee', 'statut', 'concurrence', 'porteur', 'archive', 'created_at'],
            $lignes->map(fn (Piste $p): array => [
                EcritureExportXlsx::entier($p->id),
                EcritureExportXlsx::texte($p->tiers?->raison_sociale),
                EcritureExportXlsx::texte($p->intitule),
                EcritureExportXlsx::entier($p->budget_alloue),
                EcritureExportXlsx::date($p->date_decision_estimee),
                EcritureExportXlsx::texte($p->statut),
                EcritureExportXlsx::texte($p->concurrence),
                EcritureExportXlsx::texte($p->porteur === null ? null : trim($p->porteur->prenom.' '.$p->porteur->nom)),
                EcritureExportXlsx::booleen($p->archive),
                EcritureExportXlsx::date($p->created_at),
            ]),
        );
    }

    /**
     * x-exports « suivi : activites » (EF-14.2). MEMES COLONNES ET MEMES
     * FILTRES que GET /activites (Modules\Core\Http\Controllers\
     * ActiviteController::index) : Global Scope de filiale SEUL — core.
     * activite n'a, comme son ecran de liste, aucune restriction par auteur
     * au-dela de la Policy 'viewAny'.
     *
     * @param  array{piste_id: int|null, tiers_id: int|null, type_id: int|null, du: string|null, au: string|null}  $filtres
     */
    public function activites(Utilisateur $utilisateur, Filiale $filiale, array $filtres, ?string $ip): StreamedResponse
    {
        $requete = Activite::query()
            ->where('core_activite.filiale_id', $filiale->getKey())
            ->when($filtres['piste_id'] !== null, fn ($r) => $r->where('piste_id', $filtres['piste_id']))
            ->when($filtres['tiers_id'] !== null, fn ($r) => $r->where('tiers_id', $filtres['tiers_id']))
            ->when($filtres['type_id'] !== null, fn ($r) => $r->where('type_activite_id', $filtres['type_id']))
            ->when($filtres['du'] !== null, fn ($r) => $r->whereDate('date_heure', '>=', $filtres['du']))
            ->when($filtres['au'] !== null, fn ($r) => $r->whereDate('date_heure', '<=', $filtres['au']))
            ->with(['typeActivite', 'auteur']);

        $total = (clone $requete)->count();

        $this->export->verifierPlafond('activites', $total);
        $this->export->journaliser($utilisateur->getKey(), 'activites', $filiale->getKey(), $filtres, $total, $ip);

        $lignes = $requete->orderByDesc('date_heure')->get();

        return $this->ecriture->flux(
            $this->export->nomFichier('activites', $filiale->code, Carbon::now()),
            ['id', 'piste_id', 'tiers_id', 'type_activite', 'date_heure', 'duree_minutes', 'objet', 'auteur', 'created_at'],
            $lignes->map(fn (Activite $a): array => [
                EcritureExportXlsx::entier($a->id),
                EcritureExportXlsx::entier($a->piste_id),
                EcritureExportXlsx::entier($a->tiers_id),
                EcritureExportXlsx::texte($a->typeActivite?->libelle),
                EcritureExportXlsx::date($a->date_heure),
                EcritureExportXlsx::entier($a->duree_minutes),
                EcritureExportXlsx::texte($a->objet),
                EcritureExportXlsx::texte($a->auteur === null ? null : trim($a->auteur->prenom.' '.$a->auteur->nom)),
                EcritureExportXlsx::date($a->created_at),
            ]),
        );
    }

    /**
     * x-exports « suivi : actions » (EF-14.2). MEMES COLONNES ET MEMES
     * FILTRES que GET /suivi/actions (Modules\Suivi\Http\Controllers\
     * ActionSuiviController::index) : ActionSuivi::visiblesPar() applique la
     * MEME restriction de visibilite que l'ecran.
     *
     * @param  array{responsable_id: int|null, statut: string|null, piste_id: int|null, du: string|null, au: string|null}  $filtres
     */
    public function actions(Utilisateur $utilisateur, Filiale $filiale, array $filtres, ?string $ip): StreamedResponse
    {
        $requete = ActionSuivi::visiblesPar($utilisateur)
            ->where('suivi_action_suivi.filiale_id', $filiale->getKey())
            ->when($filtres['responsable_id'] !== null, fn ($r) => $r->where('responsable_id', $filtres['responsable_id']))
            ->when($filtres['statut'] !== null, fn ($r) => $r->where('statut', $filtres['statut']))
            ->when($filtres['piste_id'] !== null, fn ($r) => $r->where('piste_id', $filtres['piste_id']))
            ->when($filtres['du'] !== null, fn ($r) => $r->whereDate('echeance', '>=', $filtres['du']))
            ->when($filtres['au'] !== null, fn ($r) => $r->whereDate('echeance', '<=', $filtres['au']))
            ->with(['piste', 'responsable']);

        $total = (clone $requete)->count();

        $this->export->verifierPlafond('actions', $total);
        $this->export->journaliser($utilisateur->getKey(), 'actions', $filiale->getKey(), $filtres, $total, $ip);

        $lignes = $requete->orderBy('echeance')->get();

        return $this->ecriture->flux(
            $this->export->nomFichier('actions', $filiale->code, Carbon::now()),
            ['id', 'piste', 'libelle', 'echeance', 'priorite', 'statut', 'responsable', 'en_retard', 'created_at'],
            $lignes->map(fn (ActionSuivi $a): array => [
                EcritureExportXlsx::entier($a->id),
                EcritureExportXlsx::texte($a->piste?->intitule),
                EcritureExportXlsx::texte($a->libelle),
                EcritureExportXlsx::date($a->echeance),
                EcritureExportXlsx::texte($a->priorite),
                EcritureExportXlsx::texte($a->statut),
                EcritureExportXlsx::texte($a->responsable === null ? null : trim($a->responsable->prenom.' '.$a->responsable->nom)),
                EcritureExportXlsx::booleen(in_array($a->statut, ActionSuivi::STATUTS_OUVERTS, true) && $a->echeance->lt(Carbon::today())),
                EcritureExportXlsx::date($a->created_at),
            ]),
        );
    }

    /**
     * x-exports « suivi : devis » (EF-14.2). MEMES COLONNES ET MEMES
     * FILTRES que GET /devis (Modules\Core\Http\Controllers\
     * DevisController::index) : Global Scope de filiale SEUL, comme l'ecran.
     * AUCUN pdf_url NI bon_accord_url (ce_qui_ne_sort_JAMAIS : aucun chemin
     * de document — un classeur circule bien plus loin qu'une reponse JSON).
     *
     * @param  array{statut: string|null, piste_id: int|null, du: string|null, au: string|null}  $filtres
     */
    public function devis(Utilisateur $utilisateur, Filiale $filiale, array $filtres, ?string $ip): StreamedResponse
    {
        $requete = Devis::query()
            ->where('core_devis.filiale_id', $filiale->getKey())
            ->when($filtres['statut'] !== null, fn ($r) => $r->where('statut', $filtres['statut']))
            ->when($filtres['piste_id'] !== null, fn ($r) => $r->where('piste_id', $filtres['piste_id']))
            ->when($filtres['du'] !== null, fn ($r) => $r->whereDate('date_emission', '>=', $filtres['du']))
            ->when($filtres['au'] !== null, fn ($r) => $r->whereDate('date_emission', '<=', $filtres['au']));

        $total = (clone $requete)->count();

        $this->export->verifierPlafond('devis', $total);
        $this->export->journaliser($utilisateur->getKey(), 'devis', $filiale->getKey(), $filtres, $total, $ip);

        $lignes = $requete->orderByDesc('id')->get();

        return $this->ecriture->flux(
            $this->export->nomFichier('devis', $filiale->code, Carbon::now()),
            ['id', 'piste_id', 'numero', 'version', 'date_emission', 'date_validite', 'date_acceptation', 'total_ht', 'total_tva', 'total_ttc', 'devise', 'statut', 'externe', 'created_at'],
            $lignes->map(fn (Devis $d): array => [
                EcritureExportXlsx::entier($d->id),
                EcritureExportXlsx::entier($d->piste_id),
                EcritureExportXlsx::texte($d->numero),
                EcritureExportXlsx::entier($d->version),
                EcritureExportXlsx::date($d->date_emission),
                EcritureExportXlsx::date($d->date_validite),
                EcritureExportXlsx::date($d->date_acceptation),
                EcritureExportXlsx::entier($d->total_ht),
                EcritureExportXlsx::entier($d->total_tva),
                EcritureExportXlsx::entier($d->total_ttc),
                EcritureExportXlsx::texte($d->devise),
                EcritureExportXlsx::texte($d->statut),
                EcritureExportXlsx::booleen($d->externe),
                EcritureExportXlsx::date($d->created_at),
            ]),
        );
    }
}
