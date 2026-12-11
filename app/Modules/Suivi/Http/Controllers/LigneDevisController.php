<?php

namespace Modules\Suivi\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Core\Http\Controllers\ControllerAbstrait;
use Modules\Core\Models\Devis;
use Modules\Suivi\Http\Controllers\Concerns\ConstruitTotauxDevis;
use Modules\Suivi\Http\Requests\EcritureLignesDevisRequest;
use Modules\Suivi\Http\Resources\DevisResumeResource;
use Modules\Suivi\Http\Resources\LigneDevisResource;
use Modules\Suivi\Http\Resources\TotauxDevisResource;
use Modules\Suivi\Models\LigneDevis as LigneDevisModele;
use Modules\Suivi\Services\CalculDevis;
use Modules\Suivi\Services\LigneDevis as LigneDevisService;

/**
 * API-L4 tag « Lignes de devis » — GET/PUT /suivi/devis/{id}/lignes. RG-30,
 * RG-34, RG-33. Controleur MINCE : delegue integralement a
 * Modules\Suivi\Services\LigneDevis (remplacement + recalcul, appelle
 * Modules\Suivi\Services\CalculDevis dans SA propre transaction) et a
 * Modules\Suivi\Policies\LigneDevisPolicy (deja livree, non modifiee).
 * Aucune requete d'ecriture ici, aucun calcul metier (CLAUDE.md § 2).
 *
 * ADR-L4-08 — LigneDevisPolicy OPERE SUR LE DEVIS PARENT, jamais sur une
 * instance de suivi_ligne_devis : l'appel se fait par authorize(ability,
 * [LigneDevisModele::class, $devis]) (Gate::callPolicyMethod retire le
 * marqueur de classe et transmet $devis comme unique argument).
 *
 * GET N'EST PAS PAGINEE (ARCHI-L4 standards.pagination._non_paginee...) et
 * NE RECALCULE RIEN : les cinq totaux stockes sur core_devis font autorite
 * (ADR-L2-05). Seule ventilation_tva, non stockee, est derivee des lignes
 * COURANTES a chaque lecture (ConstruitTotauxDevis).
 */
class LigneDevisController extends ControllerAbstrait
{
    use ConstruitTotauxDevis;

    public function __construct(
        private readonly LigneDevisService $service,
        private readonly CalculDevis $calculDevis,
    ) {}

    public function index(Request $request, int $id): JsonResponse
    {
        $devis = $this->chargerDevis($id);

        $this->authorize('viewAny', [LigneDevisModele::class, $devis]);

        $lignes = $this->lignesTrieesAvecArticle($devis);
        $totaux = $this->totauxAvecVentilation($devis, $lignes, $this->calculDevis);

        return response()->json([
            'data' => LigneDevisResource::collection($lignes),
            'devis' => new DevisResumeResource($devis, $totaux),
            'totaux' => new TotauxDevisResource($totaux),
        ]);
    }

    public function remplacer(EcritureLignesDevisRequest $request, int $id): JsonResponse
    {
        $devis = $this->chargerDevis($id);

        $this->authorize('update', [LigneDevisModele::class, $devis]);

        $this->service->remplacer(
            $devis,
            $request->validated('lignes', []),
            $request->validated('remise_globale'),
            $this->utilisateurCourant($request),
        );

        // Reinterroge plutot que de reutiliser la collection rendue par le
        // service (Illuminate\Support\Collection, sans loadMissing) : meme
        // requete, avec `article` charge, que GET (lignesTrieesAvecArticle).
        $devis->refresh();
        $lignes = $this->lignesTrieesAvecArticle($devis);
        $totaux = $this->totauxAvecVentilation($devis, $lignes, $this->calculDevis);

        return response()->json([
            'data' => LigneDevisResource::collection($lignes),
            'devis' => new DevisResumeResource($devis, $totaux),
            'totaux' => new TotauxDevisResource($totaux),
        ]);
    }

    /**
     * ARCHI-L4 — « CHARGEMENT ANTICIPE OBLIGATOIRE » : LigneDevisPolicy
     * derive son droit du devis, qui derive le sien de sa piste
     * (affectations actives -> equipe_id). Sans cet eager loading,
     * appartientA()/releveDeLequipe() declenchent un N+1 a deux etages.
     */
    private function chargerDevis(int $id): Devis
    {
        return Devis::query()
            ->with(['piste.affectationsActives.utilisateur:id,equipe_id', 'createur'])
            ->findOrFail($id);
    }
}
