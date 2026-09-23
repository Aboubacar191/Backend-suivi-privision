<?php

namespace Modules\Pilotage\Http\Controllers;

use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Modules\Core\Contracts\ResolveurParametreFiliale;
use Modules\Core\Exceptions\DonneeInvalideMetier;
use Modules\Core\Http\Controllers\ControllerAbstrait;
use Modules\Pilotage\Http\Controllers\Concerns\ResoutJeuHypotheses;
use Modules\Pilotage\Http\Requests\CreerJeuHypothesesRequest;
use Modules\Pilotage\Http\Requests\SoumettreJeuHypothesesRequest;
use Modules\Pilotage\Http\Requests\ValiderJeuHypothesesRequest;
use Modules\Pilotage\Http\Resources\JeuHypothesesResource;
use Modules\Pilotage\Http\Resources\ValeursObserveesResource;
use Modules\Pilotage\Models\JeuHypotheses;
use Modules\Pilotage\Models\SuiviPeriode;
use Modules\Pilotage\Services\AgregatJeuHypotheses;
use Modules\Pilotage\Services\CalculCascade;
use Modules\Pilotage\Services\CycleVieJeuHypotheses;
use Modules\Pilotage\Services\EnregistrementCascade;
use Modules\Pilotage\Services\ValeursObservees;

/**
 * API-L6 tag « Hypotheses » — GET/POST /pilotage/hypotheses,
 * POST /pilotage/hypotheses/{id}/soumettre, POST /pilotage/hypotheses/{id}/valider,
 * GET /pilotage/hypotheses/{id}/observe (EF-P6.1 a EF-P6.9, RG-P14, RG-P19,
 * RG-P20, ADR-L6-04, ADR-L6-05, ADR-L6-09).
 *
 * DEUX GAPS DE LIVRAISON COMBLES ICI, SIGNALES AU RAPPORT (services de L6
 * HORS PERIMETRE de la mission L6c, « livres, a utiliser tels quels ») :
 *
 * (1) Pilotage\Services\AgregatJeuHypotheses::creer() N'APPELLE PAS
 * EnregistrementCascade, alors qu'ARB-L6-06 l'exige (« TOUT jeu possede une
 * cascade des sa creation »). Sans cet appel, GET /pilotage/cascade sur un
 * jeu fraichement cree ne trouverait aucune ligne. Comble ICI par un second
 * appel explicite a Pilotage\Services\EnregistrementCascade::enregistrer()
 * — un service DEJA LIVRE, simplement appele depuis le controleur plutot
 * que depuis AgregatJeuHypotheses, sans modifier aucun fichier de service.
 *
 * (2) 'periode_trop_longue' (ARB-L6-04) et 'periode_chevauchante'
 * (ARB-L6-02, ARB-L6-03) n'ont AUCUN producteur dans les fichiers de service
 * livres (verifie par grep avant redaction : aucune occurrence dans
 * app/Modules/Pilotage/Services/). Ces deux codes sont donc jetes ICI,
 * dans le controleur, plutot que dans AgregatJeuHypotheses::creer() et
 * CycleVieJeuHypotheses::valider() comme les ADR le prescrivent — c'est un
 * ECART D'EMPLACEMENT assume, pas une invention de regle : le controle
 * anticipe reproduit exactement les bornes du CHECK/de la contrainte
 * d'exclusion deja poses en base par la migration, et l'interception du
 * SQLSTATE (23514, 23P01) reste le FILET, jamais laissee remonter en 500.
 */
class HypothesesController extends ControllerAbstrait
{
    use ResoutJeuHypotheses;

    public function __construct(
        private readonly AgregatJeuHypotheses $agregat,
        private readonly EnregistrementCascade $enregistrementCascade,
        private readonly CycleVieJeuHypotheses $cycleVie,
        private readonly ValeursObservees $valeursObservees,
        private readonly ResolveurParametreFiliale $parametres,
    ) {}

    /** @var list<string> */
    private const TRIS_VALIDES = ['date_debut', 'libelle', 'objectif_ca', 'statut', 'created_at'];

    /**
     * docs/api.md ligne 131 — GET /pilotage/hypotheses ?periode&statut.
     * AUCUN appel a authorize() : JeuHypothesesPolicy ne porte pas de
     * methode viewAny (ADR-L6-09, CINQ methodes seulement) — la visibilite
     * est entierement portee par le Global Scope (perimetreCommercial) et
     * par le scope de visibilite « les siens » pour un commercial pur. Un
     * admin_groupe recoit 200, data = [], jamais 403 (perimetre commercial
     * vide par construction).
     */
    public function index(Request $request): JsonResponse
    {
        $donnees = $request->validate([
            'page' => ['sometimes', 'integer', 'min:1'],
            'par_page' => ['sometimes', 'integer', 'min:1'],
            'periode' => ['sometimes', 'date_format:Y-m-d'],
            'statut' => ['sometimes', 'string', 'in:brouillon,en_validation,actif,archive'],
            'detail' => ['sometimes', 'string', 'in:entete,complet'],
            'tri' => ['sometimes', 'string', 'in:'.implode(',', self::TRIS_VALIDES)],
            'sens' => ['sometimes', 'string', 'in:asc,desc'],
        ]);

        $avecDetail = ($donnees['detail'] ?? 'entete') === 'complet';
        $utilisateur = $this->utilisateurCourant($request);

        $requete = JeuHypotheses::query()->with('valideur');

        if ($avecDetail) {
            $requete->with(['lignes.ligneOffre', 'repartitionMensuelle', 'repartitionCommercial.utilisateur']);
        }

        // CAS CONTRE-INTUITIF (ADR-L6-09 consequence 5) : « les siens » se
        // lit « les jeux ou j'ai une part » — un commercial PUR (aucun autre
        // role plus large) ne voit que les jeux ou repartition_commercial
        // porte son utilisateur_id. Le cumul avec un role plus large
        // (responsable_commercial, dg_filiale, dirigeant_groupe) NE RETIRE
        // JAMAIS un acces (lecon BUG-L1-14) : cette restriction ne
        // s'applique donc que lorsqu'aucun de ces roles plus larges n'est
        // porte.
        if (! $utilisateur->hasAnyRole(['responsable_commercial', 'dg_filiale', 'dirigeant_groupe']) && $utilisateur->hasRole('commercial')) {
            $requete->whereExists(function ($sous) use ($utilisateur): void {
                $sous->selectRaw('1')
                    ->from('pilotage.repartition_commercial')
                    ->whereColumn('pilotage.repartition_commercial.jeu_id', 'pilotage.jeu_hypotheses.id')
                    ->where('pilotage.repartition_commercial.utilisateur_id', $utilisateur->getKey());
            });
        }

        if (isset($donnees['periode'])) {
            $requete->where('date_debut', '<=', $donnees['periode'])->where('date_fin', '>=', $donnees['periode']);
        }

        if (isset($donnees['statut'])) {
            $requete->where('statut', $donnees['statut']);
        }

        $requete->orderBy($donnees['tri'] ?? 'date_debut', $donnees['sens'] ?? 'desc');

        $page = $requete->paginate($this->parPage($request));

        return response()->json([
            'data' => $page->getCollection()->map(fn (JeuHypotheses $jeu) => (new JeuHypothesesResource($jeu, $avecDetail))->toArray($request))->all(),
            'meta' => [
                'page' => $page->currentPage(),
                'par_page' => $page->perPage(),
                'total' => $page->total(),
                'total_pages' => $page->lastPage(),
            ],
        ]);
    }

    /**
     * docs/api.md lignes 132-136 — POST /pilotage/hypotheses. ADR-L6-04 :
     * agregat ecrit d'un seul bloc, dans une transaction, par
     * AgregatJeuHypotheses::creer(). La reponse rend TOUJOURS l'agregat
     * COMPLET (lignes, mensuel, commerciaux).
     */
    public function store(CreerJeuHypothesesRequest $request): JsonResponse
    {
        $this->authorize('create', JeuHypotheses::class);

        $utilisateur = $this->utilisateurCourant($request);
        $donnees = $request->validated();

        $this->verifierDureeMaximale($donnees['date_debut'], $donnees['date_fin']);

        $entete = [
            'filiale_id' => $utilisateur->filiale_id,
            'libelle' => $donnees['libelle'],
            'date_debut' => $donnees['date_debut'],
            'date_fin' => $donnees['date_fin'],
            'objectif_ca' => $donnees['objectif_ca'],
            'taux_closing' => $donnees['taux_closing'],
            'taux_piste_offre' => $donnees['taux_piste_offre'],
            'rdv_moyens_par_offre' => $donnees['rdv_moyens_par_offre'],
            'created_by' => $utilisateur->getKey(),
            'updated_by' => $utilisateur->getKey(),
        ];

        if (isset($donnees['scenario'])) {
            $entete['scenario'] = $donnees['scenario'];
        }

        $jeu = $this->traduireDureeExcessive(function () use ($entete, $donnees) {
            $jeu = $this->agregat->creer($entete, $donnees['lignes'], $donnees['mensuel'], $donnees['commerciaux'] ?? []);

            // GAP DE LIVRAISON (1), voir docblock de classe : ARB-L6-06 sans
            // producteur dans AgregatJeuHypotheses::creer().
            $this->enregistrementCascade->enregistrer($jeu);

            return $jeu;
        });

        $jeu = $jeu->fresh(['lignes.ligneOffre', 'repartitionMensuelle', 'repartitionCommercial.utilisateur', 'valideur']);

        return (new JeuHypothesesResource($jeu, avecDetail: true))->response()->setStatusCode(201);
    }

    /**
     * docs/api.md ligne 134 — POST /pilotage/hypotheses/{id}/soumettre
     * (EF-P6.5). L'en-tete SEUL est rendu : lignes/mensuel/commerciaux
     * n'ont pas change.
     */
    public function soumettre(SoumettreJeuHypothesesRequest $request, int $id): JsonResponse
    {
        $jeu = $this->resoudreJeuAvecId($id);

        $this->authorize('soumettre', $jeu);

        $jeu = $this->cycleVie->soumettre($jeu);

        return (new JeuHypothesesResource($jeu))->response();
    }

    /**
     * docs/api.md ligne 135 — POST /pilotage/hypotheses/{id}/valider,
     * DG uniquement (RG-P14). decision = 'approuve' -> 'actif' ;
     * decision = 'rejete' -> 'brouillon', SUCCES en 200. L'en-tete SEUL est
     * rendu.
     */
    public function valider(ValiderJeuHypothesesRequest $request, int $id): JsonResponse
    {
        $jeu = $this->resoudreJeuAvecId($id);

        $this->authorize('valider', $jeu);

        $decision = $request->validated('decision');

        if ($decision === 'approuve') {
            $this->verifierAbsenceDeChevauchement($jeu);
        }

        $jeu = $this->traduireChevauchementSql(fn () => $this->cycleVie->valider($jeu, $this->utilisateurCourant($request), $decision));

        return (new JeuHypothesesResource($jeu))->response();
    }

    /**
     * docs/api.md ligne 136 — GET /pilotage/hypotheses/{id}/observe
     * (EF-P6.8, RG-P19). NON PAGINEE : quatre valeurs, borne par
     * construction. 200 meme si aucun mois n'a d'instantane (mois_observes
     * = 0, les quatre valeurs a source = 'indisponible').
     */
    public function observer(Request $request, int $id): JsonResponse
    {
        $jeu = $this->resoudreJeuAvecId($id);

        $this->authorize('view', $jeu);

        $valeurs = $this->valeursObservees->pourJeu($jeu);
        $moisObserves = SuiviPeriode::query()->where('jeu_id', $jeu->getKey())->count();
        $seuilE4 = CalculCascade::convertirPourcentageEnDixMilliemes(
            $this->parametres->seuilEcartHypothesePct($jeu->filiale_id)
        );
        $seuilTexte = sprintf('%d.%04d', intdiv($seuilE4, 10000), $seuilE4 % 10000);

        return (new ValeursObserveesResource([
            'jeu' => $jeu,
            'moisObserves' => $moisObserves,
            'seuilEcart' => $seuilTexte,
            'valeurs' => $valeurs,
        ]))->response();
    }

    /**
     * GAP DE LIVRAISON (2), voir docblock de classe — ARB-L6-04 :
     * date_fin >= date_debut + 24 mois, verifie AVANT l'ecriture. Doublee
     * en base par CHECK chk_jeu_hypotheses_duree_max (filet, jamais atteint
     * si ce controle est correct).
     */
    private function verifierDureeMaximale(string $dateDebut, string $dateFin): void
    {
        $debut = Carbon::parse($dateDebut);
        $fin = Carbon::parse($dateFin);

        if ($fin->greaterThanOrEqualTo($debut->copy()->addMonths(24))) {
            throw new DonneeInvalideMetier(
                'periode_trop_longue',
                "La periode du {$dateDebut} au {$dateFin} depasse la duree maximale de 24 mois (ADR-L6-04)."
            );
        }
    }

    /**
     * FILET pour le controle ci-dessus : intercepte le SQLSTATE 23514
     * (check_violation) du CHECK chk_jeu_hypotheses_duree_max, jamais laisse
     * remonter en 500.
     *
     * @template TResultat
     *
     * @param  callable(): TResultat  $operation
     * @return TResultat
     */
    private function traduireDureeExcessive(callable $operation): mixed
    {
        try {
            return $operation();
        } catch (QueryException $exception) {
            if (($exception->errorInfo[0] ?? null) === '23514'
                && str_contains($exception->getMessage(), 'chk_jeu_hypotheses_duree_max')) {
                throw new DonneeInvalideMetier('periode_trop_longue', 'La periode depasse la duree maximale de 24 mois (ADR-L6-04).');
            }

            throw $exception;
        }
    }

    /**
     * GAP DE LIVRAISON (2), voir docblock de classe — ARB-L6-02, ARB-L6-03 :
     * controle ANTICIPE de RG-P14, qui NOMME les dates du jeu en conflit
     * dans le message. Exclut le jeu revise (revision_de_id) : il sera
     * archive AVANT l'activation, dans la meme transaction
     * (CycleVieJeuHypotheses::valider()), et ne compte donc pas comme un
     * conflit persistant.
     */
    private function verifierAbsenceDeChevauchement(JeuHypotheses $jeu): void
    {
        $conflit = JeuHypotheses::query()
            ->where('filiale_id', $jeu->filiale_id)
            ->where('statut', 'actif')
            ->where('id', '!=', $jeu->getKey())
            ->when($jeu->revision_de_id !== null, fn ($requete) => $requete->where('id', '!=', $jeu->revision_de_id))
            ->where('date_debut', '<=', $jeu->date_fin)
            ->where('date_fin', '>=', $jeu->date_debut)
            ->first();

        if ($conflit !== null) {
            throw new DonneeInvalideMetier(
                'periode_chevauchante',
                "La periode du jeu chevauche celle du jeu actif #{$conflit->id} ({$conflit->date_debut->toDateString()} au {$conflit->date_fin->toDateString()}) (RG-P14)."
            );
        }
    }

    /**
     * FILET pour le controle ci-dessus : intercepte le SQLSTATE 23P01
     * (exclusion_violation) de ex_jeu_hypotheses_periode_active — course
     * entre deux activations concurrentes, cas rare que le controle
     * anticipe ne peut pas voir.
     *
     * @template TResultat
     *
     * @param  callable(): TResultat  $operation
     * @return TResultat
     */
    private function traduireChevauchementSql(callable $operation): mixed
    {
        try {
            return $operation();
        } catch (QueryException $exception) {
            if (($exception->errorInfo[0] ?? null) === '23P01') {
                throw new DonneeInvalideMetier(
                    'periode_chevauchante',
                    "La periode du jeu chevauche celle d'un autre jeu actif de la filiale (RG-P14)."
                );
            }

            throw $exception;
        }
    }
}
