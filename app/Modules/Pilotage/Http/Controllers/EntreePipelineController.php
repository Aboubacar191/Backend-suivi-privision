<?php

namespace Modules\Pilotage\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Core\Http\Controllers\ControllerAbstrait;
use Modules\Core\Models\Piste;
use Modules\Pilotage\Http\Controllers\Concerns\DeriveValeurPisteEtSource;
use Modules\Pilotage\Http\Requests\CorrectionProbabiliteBaseRequest;
use Modules\Pilotage\Http\Requests\EcritureEntreePipelinePartielleRequest;
use Modules\Pilotage\Http\Requests\EcritureEntreePipelineRequest;
use Modules\Pilotage\Http\Resources\EntreePipelineResource;
use Modules\Pilotage\Models\EntreePipeline;
use Modules\Pilotage\Services\CalculProbabilite;
use Modules\Pilotage\Services\CorrectionProbabiliteBase;
use Modules\Pilotage\Services\EntreeAuPipeline;
use Modules\Pilotage\Services\HistoriqueProbabilite;
use Modules\Pilotage\Services\ModifierEntreePipeline;
use Modules\Pilotage\Services\ValeurPiste;

/**
 * API-L5 tag « Entree au pipeline » — POST/PATCH /pilotage/pistes/{id}/entree,
 * PATCH /pilotage/pistes/{id}/entree/base (RG-P02 a RG-P05, EF-P3.4,
 * EF-P3.6, EF-P5.3). Controleur MINCE : delegue integralement a
 * Pilotage\Services\EntreeAuPipeline, ModifierEntreePipeline et
 * CorrectionProbabiliteBase (deja livres, jamais reecrits) et a
 * EntreePipelinePolicy (deja livree, droit DERIVE DE LA PISTE, ADR-L5-07).
 *
 * IdPisteChemin (API-L5) : {id} designe toujours LA PISTE, jamais l'entree.
 * La piste est chargee PAR ANTICIPATION (findOrFail) puis attachee a
 * l'entree via setRelation() avant authorize(), pour que la Policy
 * n'emette aucune requete.
 */
class EntreePipelineController extends ControllerAbstrait
{
    use DeriveValeurPisteEtSource;

    public function __construct(
        private readonly EntreeAuPipeline $entreeAuPipeline,
        private readonly ModifierEntreePipeline $modifierEntreePipeline,
        private readonly CorrectionProbabiliteBase $correctionProbabiliteBase,
        private readonly CalculProbabilite $calculProbabilite,
        private readonly ValeurPiste $valeurPiste,
    ) {}

    public function store(EcritureEntreePipelineRequest $request, int $id): JsonResponse
    {
        $piste = Piste::query()->findOrFail($id);

        $this->authorize('create', [EntreePipeline::class, $piste]);

        $entree = $this->entreeAuPipeline->ouvrir(
            $piste,
            $this->utilisateurCourant($request),
            (int) $request->validated('ligne_offre_id'),
            (int) $request->validated('etape_bareme_id'),
            (int) $request->validated('montant_estime'),
        );

        return (new EntreePipelineResource($this->assembler($this->recharger($entree))))
            ->response()
            ->setStatusCode(201);
    }

    public function update(EcritureEntreePipelinePartielleRequest $request, int $id): JsonResponse
    {
        $entree = $this->entreeDeLaPisteOuAbort($id);

        $this->authorize('update', $entree);

        $entree = $this->modifierEntreePipeline->modifier(
            $entree,
            $this->utilisateurCourant($request),
            $request->has('ligne_offre_id') ? (int) $request->validated('ligne_offre_id') : null,
            $request->has('montant_estime') ? (int) $request->validated('montant_estime') : null,
        );

        return (new EntreePipelineResource($this->assembler($this->recharger($entree))))->response();
    }

    public function corrigerBase(CorrectionProbabiliteBaseRequest $request, int $id): JsonResponse
    {
        $entree = $this->entreeDeLaPisteOuAbort($id);

        $this->authorize('corrigerBase', $entree);

        $entree = $this->correctionProbabiliteBase->corriger(
            $entree,
            $this->utilisateurCourant($request),
            (string) $request->validated('probabilite_base'),
            (string) $request->validated('motif'),
        );

        return (new EntreePipelineResource($this->assembler($this->recharger($entree))))->response();
    }

    /**
     * Piste chargee par anticipation (findOrFail : 404 generique si
     * inexistante ou hors perimetre, indiscernable du module inactif) puis
     * ENTREE resolue par piste_id. « piste sans entree au pipeline » est ICI
     * un 404 et non un 409 : la ressource visee par ces deux chemins est
     * l'entree, et elle n'existe pas encore (le client doit alors appeler
     * POST /pilotage/pistes/{id}/entree).
     */
    private function entreeDeLaPisteOuAbort(int $pisteId): EntreePipeline
    {
        $piste = Piste::query()->findOrFail($pisteId);

        $entree = EntreePipeline::query()->where('piste_id', $piste->getKey())->first();

        if ($entree === null) {
            abort(404);
        }

        // La piste est deja en memoire : on l'attache pour que
        // EntreePipelinePolicy (droit derive de $entree->piste,
        // ADR-L5-07) n'ait pas a la requeter une seconde fois.
        $entree->setRelation('piste', $piste);

        return $entree;
    }

    private function recharger(EntreePipeline $entree): EntreePipeline
    {
        return $entree->fresh(['piste.tiers', 'piste.porteur', 'ligneOffre', 'bareme', 'etapeBareme', 'auteur', 'corrigePar']) ?? $entree;
    }

    /**
     * Compose le probabilite COURANTE, la valeur de piste, sa source et le
     * CA pondere — TOUS RECALCULES A LA LECTURE (ADR-L5-08), jamais stockes.
     * Meme discipline de calcul que Pilotage\Services\VuePipeline : les
     * Services deja livres (CalculProbabilite, ValeurPiste,
     * HistoriqueProbabilite::caPondere) sont APPELES, jamais reecrits.
     *
     * @return array{entree: EntreePipeline, probabilite: ?string, valeur_piste: int, source_valeur: string, ca_pondere: int}
     */
    private function assembler(EntreePipeline $entree): array
    {
        $probabilite = $this->calculProbabilite->pourPiste($entree->piste_id);
        [$valeur, $sourceValeur] = $this->valeurEtSourcePourPiste($this->valeurPiste, $entree->piste_id);

        // Une entree existe forcement ici : ValeurPiste et la source ne
        // peuvent pas etre null (RG-P11), le repli ne sert qu'a satisfaire
        // le type — jamais atteint en pratique.
        $valeur ??= 0;
        $sourceValeur ??= 'montant_estime';

        return [
            'entree' => $entree,
            'probabilite' => $probabilite,
            'valeur_piste' => $valeur,
            'source_valeur' => $sourceValeur,
            'ca_pondere' => $probabilite === null ? 0 : HistoriqueProbabilite::caPondere($valeur, $probabilite),
        ];
    }
}
