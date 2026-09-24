<?php

namespace Modules\Pilotage\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Core\Http\Controllers\ControllerAbstrait;
use Modules\Pilotage\Http\Resources\PrevisionsGroupeResource;
use Modules\Pilotage\Services\TableauDeBord;

/**
 * API-L7 operationId=consulterPrevisionsGroupe — GET /pilotage/previsions/
 * groupe (EF-P8.4, ARCHI-L7-ADDENDUM, ADR-L7-11). Route SOUS LE GROUPE DEDIE
 * ['auth:sanctum', 'module.consolide:pilotage', 'contexte.filiale'] (routes/
 * api.php), PAS sous 'module:pilotage'.
 *
 * CONTROLEUR MINCE (CLAUDE.md § 2) — delegue integralement a
 * Modules\Pilotage\Services\TableauDeBord::groupe(). SEULE OPERATION LIVREE
 * PAR CETTE MISSION.
 */
class PrevisionsController extends ControllerAbstrait
{
    public function __construct(private readonly TableauDeBord $service) {}

    public function groupe(Request $request): JsonResponse
    {
        $utilisateur = $this->utilisateurCourant($request);

        $this->authorize('voirGroupe', TableauDeBord::class);

        $filtres = $this->validerFiltres($request);

        $donnees = $this->service->groupe($utilisateur, $filtres);

        return (new PrevisionsGroupeResource($donnees))->response();
    }

    /**
     * @return array{filiale_id: list<int>|null, categorie_solution_id: int|null}
     */
    private function validerFiltres(Request $request): array
    {
        $donnees = $request->validate([
            'filiale_id' => ['sometimes', 'array'],
            'filiale_id.*' => ['integer', 'min:1'],
            // categorie_solution_id EST ACCEPTE PAR LE CONTRAT MAIS N'EST
            // PAS ENCORE APPLIQUE PAR CETTE MISSION : voir le rapport de
            // livraison, limitation documentee plutot que silencieuse.
            'categorie_solution_id' => ['sometimes', 'integer', 'min:1'],
        ]);

        return [
            'filiale_id' => isset($donnees['filiale_id']) ? array_values(array_map('intval', $donnees['filiale_id'])) : null,
            'categorie_solution_id' => isset($donnees['categorie_solution_id']) ? (int) $donnees['categorie_solution_id'] : null,
        ];
    }
}
