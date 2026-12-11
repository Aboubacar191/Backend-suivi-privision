<?php

namespace Modules\Core\Http\Controllers;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\ValidationException;
use Modules\Core\Exceptions\AccesHorsPerimetre;
use Modules\Core\Http\Controllers\Concerns\ResoutFilialeContexte;
use Modules\Core\Http\Requests\EcritureOrdreRequest;
use Modules\Core\Http\Resources\ElementReferentielResource;
use Modules\Core\Models\Referentiel;
use Modules\Core\Models\Utilisateur;
use Modules\Core\Policies\Concerns\VerifiePerimetre;
use Modules\Core\Services\ServiceRechercheReferentiel;
use Modules\Core\Services\ServiceReferentiel;
use Modules\Core\Services\ServiceReordonnancementReferentiel;

/**
 * ADR-L1-06 — UN controleur abstrait pour les cinq referentiels de filiale.
 * On factorise le COMPORTEMENT (cette classe), jamais l'IDENTITE (cinq
 * sous-classes de trois methodes, une par modele). Aucune regle de gestion
 * ici : validation (FormRequest resolue explicitement, cf. commentaire de
 * chaque methode), autorisation (Policy), delegation aux Services,
 * projection par Resource (CLAUDE.md § 2).
 */
abstract class ReferentielControllerAbstrait extends ControllerAbstrait
{
    use ResoutFilialeContexte;

    /**
     * @param  ServiceReferentiel<Referentiel>  $service
     * @param  ServiceRechercheReferentiel<Referentiel>  $recherche
     */
    public function __construct(
        protected readonly ServiceReferentiel $service,
        protected readonly ServiceRechercheReferentiel $recherche,
        protected readonly ServiceReordonnancementReferentiel $reordonnancement,
    ) {}

    /**
     * @return class-string<Referentiel>
     */
    abstract protected function modele(): string;

    /**
     * Code de regle du CDC pour le 409 « libelle deja utilise » (EF-2.1 a
     * EF-2.5, un par referentiel).
     */
    abstract protected function codeConflit(): string;

    /**
     * Demande directe (hors maquette) — crochet a surcharger par un
     * referentiel portant PLUS D'UNE contrainte unique (aujourd'hui, seul
     * FonctionDecisionnelleController le fait, pour code en plus de
     * libelle). Vide par defaut : comportement INCHANGE pour les quatre
     * autres referentiels.
     *
     * @return array<string, array{string, string}>
     */
    protected function correspondancesConflitSupplementaires(): array
    {
        return [];
    }

    /**
     * @return class-string
     */
    abstract protected function requeteCreation(): string;

    /**
     * @return class-string
     */
    abstract protected function requeteModification(): string;

    /**
     * @return class-string<EcritureOrdreRequest>
     */
    abstract protected function requeteOrdre(): string;

    public function index(Request $request): JsonResponse
    {
        $this->authorize('viewAny', $this->modele());

        $actif = $request->has('actif') ? $request->boolean('actif') : null;
        $compteRdv = $request->has('compte_rdv') ? $request->boolean('compte_rdv') : null;

        $page = $this->recherche->liste($this->modele(), $actif, $compteRdv, $this->parPage($request));

        return $this->paginee($page, ElementReferentielResource::class, $request);
    }

    /**
     * Resolution EXPLICITE de la FormRequest concrete (et non un
     * type-hint sur la methode) : le type-hint varierait d'un referentiel a
     * l'autre (EcritureTypeActiviteRequest pour TypeActivite), ce que la
     * covariance des parametres PHP interdit sur une methode heritee. La
     * resolution manuelle via le conteneur declenche malgre tout
     * authorize()/rules()/validate() (Illuminate\Contracts\Validation\ValidatesWhenResolved),
     * exactement comme l'injection automatique.
     */
    public function store(Request $request): JsonResponse
    {
        $this->authorize('create', $this->modele());

        /** @var FormRequest $formulaire */
        $formulaire = app($this->requeteCreation());
        $donnees = $formulaire->validated();

        $utilisateur = $this->utilisateurCourant($request);
        $donnees['filiale_id'] = $this->resoudreFilialeCible($donnees['filiale_id'] ?? null, $utilisateur);

        $ligne = $this->traduireConflitUnicite(
            fn () => $this->service->creer($this->modele(), $donnees, $utilisateur),
            $this->codeConflit(),
            'Ce libelle est deja utilise dans cette filiale.',
            $this->correspondancesConflitSupplementaires(),
        );

        return (new ElementReferentielResource($ligne))->response()->setStatusCode(201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $ligne = $this->modele()::query()->find($id);

        if ($ligne === null) {
            abort(404);
        }

        $this->authorize('update', $ligne);

        /** @var FormRequest $formulaire */
        $formulaire = app($this->requeteModification());
        $donnees = $formulaire->validated();

        $ligne = $this->traduireConflitUnicite(
            fn () => $this->service->modifier($ligne, $donnees, $this->utilisateurCourant($request)),
            $this->codeConflit(),
            'Ce libelle est deja utilise dans cette filiale.',
            $this->correspondancesConflitSupplementaires(),
        );

        return (new ElementReferentielResource($ligne))->response();
    }

    public function reordonner(Request $request): Response
    {
        /** @var EcritureOrdreRequest $formulaire */
        $formulaire = app($this->requeteOrdre());
        $elements = (array) $formulaire->validated('elements');

        $paires = [];

        foreach ($elements as $element) {
            $ligne = $this->modele()::query()->findOrFail($element['id']);
            $this->authorize('update', $ligne);

            $paires[] = [$ligne, $element['ordre']];
        }

        $this->reordonnancement->appliquer($paires, $this->utilisateurCourant($request));

        return response()->noContent();
    }

    /**
     * @throws ValidationException
     * @throws AccesHorsPerimetre
     */
    private function resoudreFilialeCible(?int $filialeIdFournie, Utilisateur $utilisateur): int
    {
        if ($filialeIdFournie !== null) {
            // BUG-L1-01 (QA-L1, CA-14) : objet_id=null litteral alors que
            // objet_type=$this->modele() (une classe, jamais nulle) violait
            // core_journal_audit.chk_journal_audit_objet ; la ligne
            // n'etait de toute facon pas creee au moment du refus (aucune
            // instance de $this->modele() n'existe encore). L'objet
            // REELLEMENT refuse est la filiale visee par la creation, dont
            // l'identifiant est deja connu ici — meme convention que
            // ContexteFiliale et ModuleFilialePolicy::view().
            if (! VerifiePerimetre::dansLePerimetre($utilisateur, $filialeIdFournie, 'contexte_filiale', $filialeIdFournie)) {
                throw new AccesHorsPerimetre;
            }

            return $filialeIdFournie;
        }

        $filialeContexte = $this->filialeContexteUnique($utilisateur);

        if ($filialeContexte === null) {
            throw ValidationException::withMessages([
                'filiale_id' => ['La filiale est obligatoire : le contexte courant ne designe pas une filiale unique.'],
            ]);
        }

        return $filialeContexte;
    }
}
