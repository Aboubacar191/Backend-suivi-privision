<?php

namespace Modules\Suivi\Http\Controllers;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Core\Http\Controllers\ControllerAbstrait;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Utilisateur;
use Modules\Suivi\Http\Resources\IndicateursCommerciauxResource;
use Modules\Suivi\Http\Resources\TableauBordCommercialSuiviResource;
use Modules\Suivi\Http\Resources\TableauBordEquipeSuiviResource;
use Modules\Suivi\Http\Resources\TableauDeBordGroupeResource;
use Modules\Suivi\Services\TableauDeBord;

/**
 * API-L7 tag « Tableaux de bord suivi » — GET /suivi/tableaux-de-bord/
 * commercial (EF-12.1), /equipe (EF-12.2), /groupe (EF-12.3,
 * ARCHI-L7-ADDENDUM, ADR-L7-11) et GET /suivi/indicateurs (EF-12.4, Should).
 * groupe() vit SOUS LE GROUPE DEDIE ['auth:sanctum', 'module.consolide:
 * suivi', 'contexte.filiale'] ; les trois autres SOUS ['auth:sanctum',
 * 'module:suivi', 'contexte.filiale'] (routes/api.php).
 *
 * CONTROLEUR MINCE (CLAUDE.md § 2) : aucune requete base, aucun calcul —
 * delegue integralement a Modules\Suivi\Services\TableauDeBord.
 */
class TableauDeBordController extends ControllerAbstrait
{
    public function __construct(private readonly TableauDeBord $service) {}

    public function groupe(Request $request): JsonResponse
    {
        $utilisateur = $this->utilisateurCourant($request);

        $this->authorize('voirGroupe', TableauDeBord::class);

        $filtres = $this->validerFiltresGroupe($request);

        $donnees = $this->service->groupe($utilisateur, $filtres);

        return (new TableauDeBordGroupeResource($donnees))->response();
    }

    /**
     * API-L7 operationId=tableauDeBordCommercialSuivi — ARB-L7-09 :
     * ?commercial_id est un SUJET, pas un filtre. ABSENT : l'appelant
     * lui-meme. PRESENT : resolu SANS findOrFail (un compte inexistant et
     * un compte hors perimetre d'encadrement rendent le MEME 403,
     * indiscernables a dessein — sinon cette route serait un oracle
     * d'existence de comptes).
     */
    public function commercial(Request $request): JsonResponse
    {
        $utilisateur = $this->utilisateurCourant($request);

        $donnees = $request->validate([
            'commercial_id' => ['sometimes', 'integer', 'min:1'],
            'du' => ['sometimes', 'date_format:Y-m-d'],
            'au' => ['sometimes', 'date_format:Y-m-d', 'after_or_equal:du'],
            'type_activite_id' => ['sometimes', 'integer', 'min:1'],
            'categorie_solution_id' => ['sometimes', 'integer', 'min:1'],
        ]);

        $sujet = isset($donnees['commercial_id'])
            ? Utilisateur::query()->find($donnees['commercial_id'])
            : $utilisateur;

        $this->authorize('voirCommercial', [TableauDeBord::class, $sujet]);

        if ($sujet === null) {
            // INATTEIGNABLE A L'EXECUTION : TableauDeBordPolicy::
            // voirCommercial() retourne false pour un sujet null, ce qui
            // fait deja lever authorize() ci-dessus. Narrowing pour
            // Larastan uniquement (assert() et @var inline interdits par la
            // consigne du projet, voir Modules\Core\Http\Resources\Concerns\
            // FormateDate) : l'autorisation reste PORTEE PAR LA POLICY, pas
            // par ce garde.
            throw new AuthorizationException;
        }

        $filiale = Filiale::query()->findOrFail($this->filialeDuContexte($request, $utilisateur));

        $filtres = [
            'du' => $donnees['du'] ?? null,
            'au' => $donnees['au'] ?? null,
            'type_activite_id' => isset($donnees['type_activite_id']) ? (int) $donnees['type_activite_id'] : null,
            'categorie_solution_id' => isset($donnees['categorie_solution_id']) ? (int) $donnees['categorie_solution_id'] : null,
        ];

        $resultat = $this->service->commercial($sujet, $filiale, $filtres);

        return (new TableauBordCommercialSuiviResource($resultat))->response();
    }

    /**
     * API-L7 operationId=tableauDeBordEquipeSuivi — ?equipe_id et
     * ?commercial_id sont ici des FILTRES : intersectes avec le perimetre,
     * une valeur hors perimetre rend un ENSEMBLE VIDE, jamais un 403.
     */
    public function equipe(Request $request): JsonResponse
    {
        $utilisateur = $this->utilisateurCourant($request);

        $this->authorize('voirEquipe', TableauDeBord::class);

        $donnees = $request->validate([
            'equipe_id' => ['sometimes', 'integer', 'min:1'],
            'commercial_id' => ['sometimes', 'integer', 'min:1'],
            'du' => ['sometimes', 'date_format:Y-m-d'],
            'au' => ['sometimes', 'date_format:Y-m-d', 'after_or_equal:du'],
            'type_activite_id' => ['sometimes', 'integer', 'min:1'],
            'categorie_solution_id' => ['sometimes', 'integer', 'min:1'],
        ]);

        $filiale = Filiale::query()->findOrFail($this->filialeDuContexte($request, $utilisateur));

        $filtres = [
            'equipe_id' => isset($donnees['equipe_id']) ? (int) $donnees['equipe_id'] : null,
            'commercial_id' => isset($donnees['commercial_id']) ? (int) $donnees['commercial_id'] : null,
            'du' => $donnees['du'] ?? null,
            'au' => $donnees['au'] ?? null,
            'type_activite_id' => isset($donnees['type_activite_id']) ? (int) $donnees['type_activite_id'] : null,
            'categorie_solution_id' => isset($donnees['categorie_solution_id']) ? (int) $donnees['categorie_solution_id'] : null,
        ];

        $resultat = $this->service->equipe($utilisateur, $filiale, $filtres);

        return (new TableauBordEquipeSuiviResource($resultat))->response();
    }

    /**
     * API-L7 operationId=consulterIndicateursCommerciaux — ?filiale_id EST
     * REPETABLE ET INTERSECTE AVEC LE PERIMETRE COMMERCIAL DE L'APPELANT
     * (perimetreCommercial(), jamais filialesAutorisees() : admin_groupe
     * n'a AUCUN acces au contenu commercial, ADR-L1-11).
     */
    public function indicateurs(Request $request): JsonResponse
    {
        $utilisateur = $this->utilisateurCourant($request);

        $this->authorize('voirIndicateurs', TableauDeBord::class);

        $donnees = $request->validate([
            'filiale_id' => ['sometimes', 'array'],
            'filiale_id.*' => ['integer', 'min:1'],
            'equipe_id' => ['sometimes', 'integer', 'min:1'],
            'commercial_id' => ['sometimes', 'integer', 'min:1'],
            'du' => ['sometimes', 'date_format:Y-m-d'],
            'au' => ['sometimes', 'date_format:Y-m-d', 'after_or_equal:du'],
            'type_activite_id' => ['sometimes', 'integer', 'min:1'],
            'categorie_solution_id' => ['sometimes', 'integer', 'min:1'],
        ]);

        $perimetre = $utilisateur->perimetreCommercial();

        $perimetreEffectif = isset($donnees['filiale_id'])
            ? array_values(array_intersect($perimetre, array_map('intval', $donnees['filiale_id'])))
            : $perimetre;

        $filtres = [
            'equipe_id' => isset($donnees['equipe_id']) ? (int) $donnees['equipe_id'] : null,
            'commercial_id' => isset($donnees['commercial_id']) ? (int) $donnees['commercial_id'] : null,
            'du' => $donnees['du'] ?? null,
            'au' => $donnees['au'] ?? null,
        ];

        $resultat = $this->service->indicateurs($perimetreEffectif, $filtres);

        return (new IndicateursCommerciauxResource($resultat))->response();
    }

    /**
     * @return array{filiale_id: list<int>|null, du: string|null, au: string|null, type_activite_id: int|null}
     */
    private function validerFiltresGroupe(Request $request): array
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
