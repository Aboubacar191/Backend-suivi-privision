<?php

namespace Modules\Suivi\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Core\Http\Controllers\ControllerAbstrait;
use Modules\Suivi\Http\Resources\TableauDeBordGroupeResource;
use Modules\Suivi\Services\TableauDeBord;

/**
 * API-L7 operationId=tableauDeBordGroupeSuivi — GET /suivi/tableaux-de-bord/
 * groupe (EF-12.3, ARCHI-L7-ADDENDUM, ADR-L7-11). Route SOUS LE GROUPE DEDIE
 * ['auth:sanctum', 'module.consolide:suivi', 'contexte.filiale'] (routes/
 * api.php), PAS sous 'module:suivi'.
 *
 * CONTROLEUR MINCE (CLAUDE.md § 2) : aucune requete base, aucun calcul —
 * delegue integralement a Modules\Suivi\Services\TableauDeBord::groupe().
 * SEULE OPERATION LIVREE PAR CETTE MISSION.
 */
class TableauDeBordController extends ControllerAbstrait
{
    public function __construct(private readonly TableauDeBord $service) {}

    public function groupe(Request $request): JsonResponse
    {
        $utilisateur = $this->utilisateurCourant($request);

        $this->authorize('voirGroupe', TableauDeBord::class);

        $filtres = $this->validerFiltres($request);

        $donnees = $this->service->groupe($utilisateur, $filtres);

        return (new TableauDeBordGroupeResource($donnees))->response();
    }

    /**
     * @return array{filiale_id: list<int>|null, du: string|null, au: string|null, type_activite_id: int|null}
     */
    private function validerFiltres(Request $request): array
    {
        $donnees = $request->validate([
            'filiale_id' => ['sometimes', 'array'],
            'filiale_id.*' => ['integer', 'min:1'],
            'du' => ['sometimes', 'date_format:Y-m-d'],
            'au' => ['sometimes', 'date_format:Y-m-d', 'after_or_equal:du'],
            'type_activite_id' => ['sometimes', 'integer', 'min:1'],
            // categorie_solution_id EST ACCEPTE PAR LE CONTRAT (EF-12.6) MAIS
            // N'EST PAS ENCORE APPLIQUE PAR CETTE MISSION : voir le rapport
            // de livraison, limitation documentee plutot que silencieuse.
            'categorie_solution_id' => ['sometimes', 'integer', 'min:1'],
        ]);

        return [
            'filiale_id' => isset($donnees['filiale_id']) ? array_values(array_map('intval', $donnees['filiale_id'])) : null,
            'du' => $donnees['du'] ?? null,
            'au' => $donnees['au'] ?? null,
            'type_activite_id' => isset($donnees['type_activite_id']) ? (int) $donnees['type_activite_id'] : null,
        ];
    }
}
