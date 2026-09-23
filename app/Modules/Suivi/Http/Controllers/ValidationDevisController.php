<?php

namespace Modules\Suivi\Http\Controllers;

use Illuminate\Database\Eloquent\Collection as CollectionEloquent;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Modules\Core\Http\Controllers\ControllerAbstrait;
use Modules\Core\Models\Devis;
use Modules\Suivi\Http\Controllers\Concerns\ConstruitTotauxDevis;
use Modules\Suivi\Http\Requests\EcritureDecisionValidationRequest;
use Modules\Suivi\Http\Requests\SoumissionDevisRequest;
use Modules\Suivi\Http\Resources\DevisResumeResource;
use Modules\Suivi\Http\Resources\ValidationDevisEnAttenteResource;
use Modules\Suivi\Http\Resources\ValidationDevisResource;
use Modules\Suivi\Models\LigneDevis as LigneDevisModele;
use Modules\Suivi\Models\ValidationDevis as ValidationDevisModele;
use Modules\Suivi\Services\CalculDevis;
use Modules\Suivi\Services\CircuitValidationDevis;

/**
 * API-L4 tag « Validation » — POST /suivi/devis/{id}/soumettre, GET
 * /suivi/validations-devis (ARB-L4-07), POST /suivi/devis/{id}/validation.
 * RG-31, RG-32, RG-33. Controleur MINCE : delegue integralement a
 * Modules\Suivi\Services\CircuitValidationDevis (deja livre, NON modifie —
 * SEUL ecrivain de suivi.validation_devis et des transitions de statut du
 * circuit) et aux Policies deja livrees : LigneDevisPolicy::update pour
 * l'acces au devis parent (soumettre, meme profil de droit que le PUT des
 * lignes et que POST .../version — RG-06, soumettre est une ecriture),
 * ValidationDevisPolicy::viewAny/valider pour le circuit lui-meme. Aucune
 * requete d'ecriture ici, aucun calcul metier (CLAUDE.md § 2).
 *
 * Les exceptions jetees par les Services (Modules\Core\Exceptions\
 * ConflitDonnees, RefusMetier, DonneeInvalideMetier) RENDENT DEJA LEUR
 * REPONSE HTTP ELLES-MEMES (API-L4) : ce controleur ne les attrape pas pour
 * les retraduire.
 *
 * middleware 'module:suivi' EN PREMIER (routes/api.php, groupe /v1/suivi) :
 * module inactif -> 404, jamais 403 (API-L4).
 */
class ValidationDevisController extends ControllerAbstrait
{
    use ConstruitTotauxDevis;

    /**
     * API-L4 components.schemas.MotifDeclenchement, RECOPIEE A L'IDENTIQUE
     * (ARCHI-L4 standards.motifs_de_declenchement_RG_31) — jamais inventee.
     * Sert a valider le parametre `motif` de GET /suivi/validations-devis.
     *
     * @var list<string>
     */
    private const MOTIFS_DECLENCHEMENT = [
        'remise_superieure_au_taux_autorise',
        'prix_sous_le_plancher',
        'ligne_hors_catalogue',
        'total_superieur_au_seuil_1',
        'total_superieur_au_seuil_2',
    ];

    public function __construct(
        private readonly CircuitValidationDevis $service,
        private readonly CalculDevis $calculDevis,
    ) {}

    /**
     * POST /suivi/devis/{id}/soumettre — RG-31, RG-32, ARB-L4-02. AUCUN
     * corps de requete (SoumissionDevisRequest). 200 si le devis part
     * 'valide' (aucun declencheur, ou auto-validation d'un dirigeant),
     * 202 s'il part 'en_validation' — LE MEME SCHEMA sert aux deux, le
     * discriminant est devis.statut, jamais le seul code HTTP (API-L4).
     */
    public function soumettre(SoumissionDevisRequest $request, int $id): JsonResponse
    {
        $devis = $this->chargerDevisAvecPisteEtAuteur($id);

        $this->authorize('update', [LigneDevisModele::class, $devis]);

        $lignes = $this->lignesTrieesAvecArticle($devis);

        $resultat = $this->service->soumettre($devis, $this->lignesPourControleRemise($lignes), $devis->total_ht);

        // Aucune ligne n'est ecrite par une soumission (RG-34 ne recalcule
        // rien ici) : $lignes reste valide pour la ventilation TVA. $devis
        // est DEJA A JOUR (statut/numero) — Modules\Suivi\Services\
        // CircuitValidationDevis::soumettre() et NumerotationDevis::
        // attribuer() mutent CETTE MEME instance, jamais une copie.
        $totaux = $this->totauxAvecVentilation($devis, $lignes, $this->calculDevis);

        $validations = ValidationDevisModele::query()
            ->where('devis_id', $devis->getKey())
            ->orderBy('created_at')
            ->orderBy('niveau')
            ->orderBy('id')
            ->get();

        return response()->json([
            'devis' => new DevisResumeResource($devis, $totaux),
            'validations' => ValidationDevisResource::collection($validations),
            'motifs_declenchement' => $resultat['motifs_declenchement'],
            'auto_validee' => $resultat['auto_validee'],
        ], $resultat['statut'] === 'valide' ? 200 : 202);
    }

    /**
     * GET /suivi/validations-devis — ARB-L4-07 : la file des decisions que
     * l'appelant PEUT reellement prendre. ValidationDevisPolicy::viewAny
     * EST IDENTIQUE BRANCHE POUR BRANCHE a ::valider (API-L4) : on ne liste
     * que ce qu'on peut decider. Pagination standard (defaut 25, max 100,
     * jamais rejetee au-dela de 100).
     *
     * meta.total EST COMPTE APRES TOUS LES FILTRES (CA-19bis) : Global
     * Scope de filiale + decision='en_attente' (Suivi\Services\
     * CircuitValidationDevis::fileAttente, index partiel), niveau decidable
     * par l'appelant, exclusion de l'auteur (RG-31), ordre des niveaux,
     * PUIS le filtre `motif` applique ici.
     *
     * `motif` — CORRESPONDANCE EXACTE DE CODE et non une sous-chaine :
     * Suivi\Services\CircuitValidationDevis::fileAttente() rend deja un
     * ENSEMBLE PETIT (dizaines de lignes, ARCHI-L4), le filtre s'applique
     * donc EN MEMOIRE sur les codes DEJA DECOUPES (motif_declenchement est
     * publie comme un tableau, ValidationDevisResource) : contrairement au
     * filtre substring decrit par ARCHI-L4 pour un filtre SQL, cette forme
     * ne peut PAS confondre un code prefixe/suffixe d'un autre — aucune
     * dette a poser ici.
     *
     * Chargement par LOT (whereIn), jamais un par element : sans cela,
     * chaque ligne de la page couterait sa propre requete de devis et sa
     * propre requete de lignes (requetes_max_ecran_liste = 12, ARCHI-L4).
     */
    public function index(Request $request): JsonResponse
    {
        $this->authorize('viewAny', ValidationDevisModele::class);

        $request->validate([
            'page' => ['sometimes', 'integer', 'min:1'],
            'par_page' => ['sometimes', 'integer', 'min:1'],
            'niveau' => ['sometimes', 'integer', 'in:1,2'],
            'motif' => ['sometimes', 'string', 'in:'.implode(',', self::MOTIFS_DECLENCHEMENT)],
        ]);

        $utilisateur = $this->utilisateurCourant($request);
        $niveauDemande = $request->filled('niveau') ? $request->integer('niveau') : null;

        $lignes = $this->service->fileAttente($utilisateur, $niveauDemande);

        if (($motif = $request->query('motif')) !== null) {
            $lignes = $lignes->filter(
                fn (ValidationDevisModele $ligne): bool => in_array($motif, explode(',', (string) $ligne->motif_declenchement), true)
            )->values();
        }

        $total = $lignes->count();
        $page = max(1, (int) $request->query('page', 1));
        $parPage = $this->parPage($request);
        $elements = $lignes->slice(($page - 1) * $parPage, $parPage)->values();

        $devisIds = $elements->pluck('devis_id')->unique()->values();

        $devisParId = Devis::query()->whereIn('id', $devisIds)->with('createur')->get()->keyBy('id');
        $lignesParDevis = LigneDevisModele::query()
            ->whereIn('devis_id', $devisIds)
            ->with('article')
            ->orderBy('ordre')
            ->orderBy('id')
            ->get()
            ->groupBy('devis_id');

        $elements->each(function (ValidationDevisModele $ligne) use ($devisParId): void {
            $devis = $devisParId->get($ligne->devis_id);

            if ($devis !== null) {
                $ligne->setRelation('devis', $devis);
            }
        });

        $data = $elements
            ->map(function (ValidationDevisModele $ligne) use ($lignesParDevis): ValidationDevisEnAttenteResource {
                /** @var CollectionEloquent<int, LigneDevisModele> $lignesDuDevis */
                $lignesDuDevis = $lignesParDevis->get($ligne->devis_id) ?? new CollectionEloquent;

                $totaux = $this->totauxAvecVentilation($ligne->devis, $lignesDuDevis, $this->calculDevis);

                return new ValidationDevisEnAttenteResource($ligne, $totaux);
            })
            ->values()
            ->all();

        $paginateur = new LengthAwarePaginator($elements->all(), $total, $parPage, $page);

        return response()->json([
            'data' => $data,
            'meta' => [
                'page' => $paginateur->currentPage(),
                'par_page' => $paginateur->perPage(),
                'total' => $paginateur->total(),
                'total_pages' => $paginateur->lastPage(),
            ],
        ]);
    }

    /**
     * POST /suivi/devis/{id}/validation — RG-31, RG-32, RG-33. Le niveau
     * decide n'est jamais choisi par le controleur : Modules\Suivi\
     * Services\CircuitValidationDevis::decider() resout LUI-MEME le plus
     * petit niveau encore 'en_attente' du devis.
     *
     * 404 — devis inexistant/hors perimetre/module inactif (findOrFail,
     * Global Scope), OU AUCUNE ligne de validation 'en_attente' sur ce
     * devis (ressource visee par l'operation absente, API-L4 : distinct du
     * 409 'validation_deja_decidee', reserve au cas ou la ligne EXISTE et
     * porte deja une decision).
     */
    public function decider(EcritureDecisionValidationRequest $request, int $id): JsonResponse
    {
        $devis = $this->chargerDevisAvecPisteEtAuteur($id);

        $validationEnAttente = ValidationDevisModele::query()
            ->where('devis_id', $devis->getKey())
            ->where('decision', 'en_attente')
            ->orderBy('niveau')
            ->first();

        if ($validationEnAttente === null) {
            abort(404);
        }

        $validationEnAttente->setRelation('devis', $devis);

        $this->authorize('valider', $validationEnAttente);

        $niveau = $request->validated('niveau');

        $decidee = $this->service->decider(
            $devis,
            $this->utilisateurCourant($request),
            (string) $request->validated('decision'),
            $request->validated('commentaire'),
            $niveau === null ? null : (int) $niveau,
        );

        // CircuitValidationDevis::valider()/rejeter() ecrivent le devis via
        // $validation->devis — une instance de relation DISTINCTE de celle
        // detenue ici (meme raisonnement que LigneDevisController::
        // remplacer()) : reinterroger plutot que de faire confiance a
        // l'objet en memoire.
        $devis->refresh();

        $validations = ValidationDevisModele::query()
            ->where('devis_id', $devis->getKey())
            ->with('valideur')
            ->orderBy('created_at')
            ->orderBy('niveau')
            ->orderBy('id')
            ->get();

        $decideeChargee = $validations->firstWhere('id', $decidee->getKey()) ?? $decidee;

        $totaux = $this->totauxAvecVentilation($devis, $this->lignesTrieesAvecArticle($devis), $this->calculDevis);

        return response()->json([
            'validation' => new ValidationDevisResource($decideeChargee),
            'devis' => new DevisResumeResource($devis, $totaux),
            'validations' => ValidationDevisResource::collection($validations),
        ]);
    }

    /**
     * ARCHI-L4 — « CHARGEMENT ANTICIPE OBLIGATOIRE » : LigneDevisPolicy et
     * ValidationDevisPolicy derivent leur droit du devis, qui derive le
     * sien de sa piste (affectations actives -> equipe_id). `createur` est
     * charge pour Modules\Suivi\Services\ControleRemise (taux_remise_max de
     * l'auteur) et pour la projection DevisResume.created_by.
     */
    private function chargerDevisAvecPisteEtAuteur(int $id): Devis
    {
        return Devis::query()
            ->with(['piste.affectationsActives.utilisateur:id,equipe_id', 'createur'])
            ->findOrFail($id);
    }

    /**
     * ARCHI-L4 § ADR-L4-04 — assemble le tableau attendu par
     * Modules\Suivi\Services\CircuitValidationDevis::soumettre() /
     * Modules\Suivi\Services\ControleRemise::evaluer() : PURE PROJECTION de
     * colonnes deja chargees (aucune requete ici), pas une regle de
     * gestion — le calcul et la decision restent dans les Services
     * (CLAUDE.md § 2).
     *
     * @param  CollectionEloquent<int, LigneDevisModele>  $lignes  DOIT porter la relation `article` chargee
     * @return list<array{article_id: ?int, prix_unitaire_ht: int, remise_pct: string, prix_plancher: ?int, remise_max: ?string}>
     */
    private function lignesPourControleRemise(CollectionEloquent $lignes): array
    {
        return $lignes->map(static fn (LigneDevisModele $ligne): array => [
            'article_id' => $ligne->article_id,
            'prix_unitaire_ht' => $ligne->prix_unitaire_ht,
            'remise_pct' => (string) $ligne->remise_pct,
            'prix_plancher' => $ligne->article?->prix_plancher,
            'remise_max' => $ligne->article?->remise_max === null ? null : (string) $ligne->article->remise_max,
        ])->values()->all();
    }
}
