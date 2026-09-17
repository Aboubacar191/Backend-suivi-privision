<?php

namespace Modules\Suivi\Http\Controllers;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Modules\Core\Http\Controllers\ControllerAbstrait;
use Modules\Core\Models\Utilisateur;
use Modules\Core\Policies\Concerns\RolesCumules;
use Modules\Suivi\Http\Resources\LigneChargePortefeuilleResource;
use Modules\Suivi\Services\ChargePortefeuille;

/**
 * API-L3 tag Portefeuilles — GET /suivi/portefeuilles/charge (ARB-L3-03).
 * Controleur MINCE : delegue le CALCUL a
 * Modules\Suivi\Services\ChargePortefeuille::pourCommerciaux() (deja livre),
 * UNE SEULE requete groupee par table source, jamais une requete par ligne.
 *
 * AUCUNE POLICY DEDIEE N'EXISTE POUR CETTE VUE (ni dans ARCHI-L3, ni dans
 * les cinq Policies deja livrees) : a la difference de TOUTE autre reponse
 * 403 de ce contrat, la description de l'operation ne nomme aucun fichier
 * ni ligne de production. C'est la seule raison pour laquelle ce controleur
 * porte lui-meme la verification de role (garantirEncadrement), au lieu de
 * deleguer a $this->authorize() : lever une Illuminate\Auth\Access\
 * AuthorizationException reproduit EXACTEMENT le rendu qu'une Policy
 * produirait (renderer AccessDeniedHttpException de bootstrap/app.php,
 * { message, code: 'RG-06' }), sans creer de classe de Policy (hors
 * perimetre de cette mission). Signale au rapport de livraison pour
 * arbitrage tech-lead si un Policy dedie doit finalement exister.
 */
class ChargePortefeuilleController extends ControllerAbstrait
{
    /** @var list<string> */
    private const ROLES_AUTORISES = ['responsable_commercial', 'dg_filiale', 'dirigeant_groupe', 'admin_groupe'];

    public function __construct(private readonly ChargePortefeuille $service) {}

    public function index(Request $request): JsonResponse
    {
        $utilisateur = $this->utilisateurCourant($request);

        $this->garantirEncadrement($utilisateur);

        $request->validate([
            'commercial_id' => ['sometimes', 'integer', 'min:1'],
            'equipe_id' => ['sometimes', 'integer', 'min:1'],
        ]);

        $requeteCommerciaux = $this->requeteCommerciauxVisibles($utilisateur);

        if (($commercialId = $request->integer('commercial_id')) > 0) {
            $requeteCommerciaux->where('id', $commercialId);
        }

        if (($equipeId = $request->integer('equipe_id')) > 0) {
            $requeteCommerciaux->where('equipe_id', $equipeId);
        }

        $commerciaux = $requeteCommerciaux->orderBy('id')->get();
        $lignes = $this->construireLignes($commerciaux);

        $page = $this->paginerEnMemoire($lignes->all(), $request);

        return $this->paginee($page, LigneChargePortefeuilleResource::class, $request);
    }

    /**
     * UNE SEULE paire de requetes groupees pour TOUS les commerciaux du
     * perimetre (ADR-L3-03, Modules\Suivi\Services\ChargePortefeuille::
     * pourCommerciaux) : jamais une requete par ligne, quelle que soit la
     * taille de $commerciaux.
     *
     * @param  Collection<int, Utilisateur>  $commerciaux
     * @return Collection<int, array{commercial: Utilisateur, equipe_id: int|null, comptes_actifs: int, montant_potentiel_total: int, comptes_non_travailles: int, actions_en_retard: int}>
     */
    private function construireLignes($commerciaux)
    {
        /** @var list<int> $utilisateurIds */
        $utilisateurIds = $commerciaux->map(fn (Utilisateur $u): int => (int) $u->getKey())->all();

        $statistiques = $this->service->pourCommerciaux($utilisateurIds);

        return $commerciaux
            ->map(function (Utilisateur $commercial) use ($statistiques): array {
                $stats = $statistiques[$commercial->getKey()] ?? [
                    'comptes_actifs' => 0,
                    'montant_potentiel_total' => 0,
                    'comptes_non_travailles' => 0,
                    'actions_en_retard' => 0,
                ];

                return array_merge(
                    ['commercial' => $commercial, 'equipe_id' => $commercial->equipe_id],
                    $stats,
                );
            })
            ->sortByDesc('comptes_actifs')
            ->values();
    }

    /**
     * Vue d'ENCADREMENT (API-L3) : un commercial lit son propre portefeuille
     * par GET /suivi/affectations?commercial_id=lui, jamais la charge de ses
     * pairs. admin_groupe est laisse passer (perimetreCommercial() n'est pas
     * en jeu ici, cette vue n'interroge pas suivi.affectation_compte sous
     * Global Scope) mais requeteCommerciauxVisibles() ne lui ouvre aucune
     * branche : il obtient une page vide, jamais un refus.
     */
    private function garantirEncadrement(Utilisateur $utilisateur): void
    {
        if (! RolesCumules::unRoleParmi($utilisateur, self::ROLES_AUTORISES)) {
            throw new AuthorizationException("Cette vue est reservee a l'encadrement (responsable_commercial, dg_filiale, dirigeant_groupe).");
        }
    }

    /**
     * Utilisateur N'A PAS de Global Scope de filiale (ADR-L1-04) : ce
     * perimetre est construit ICI, en UNION des contributions de chaque
     * role porte (meme principe que Utilisateur::perimetreCommercial()),
     * jamais une intersection — cumuler dg_filiale et dirigeant_groupe
     * elargit l'acces, il ne le retreint pas.
     *
     * @return Builder<Utilisateur>
     */
    private function requeteCommerciauxVisibles(Utilisateur $utilisateur): Builder
    {
        return Utilisateur::query()->role('commercial')->where(function (Builder $requete) use ($utilisateur): void {
            $requete->whereRaw('1 = 0');

            if (RolesCumules::unRoleParmi($utilisateur, ['responsable_commercial']) && $utilisateur->equipe_id !== null) {
                $requete->orWhere('equipe_id', $utilisateur->equipe_id);
            }

            if (RolesCumules::unRoleParmi($utilisateur, ['dg_filiale']) && $utilisateur->filiale_id !== null) {
                $requete->orWhere('filiale_id', $utilisateur->filiale_id);
            }

            if (RolesCumules::unRoleParmi($utilisateur, ['dirigeant_groupe'])) {
                $filiales = $utilisateur->perimetreDeSupervision();

                if ($filiales !== []) {
                    $requete->orWhereIn('filiale_id', $filiales);
                }
            }
        });
    }

    /**
     * Pagination EN MEMOIRE, volontaire : le tri impose par API-L3
     * (comptes_actifs decroissant) porte sur une valeur CALCULEE par
     * Modules\Suivi\Services\ChargePortefeuille, absente de core.utilisateur
     * — aucune colonne SQL ne permet un ORDER BY ni un LIMIT/OFFSET natifs
     * sans dupliquer l'agregation du service. Le jeu reste BORNE (le
     * perimetre entier d'une filiale de commerciaux, jamais plus), et
     * seulement DEUX requetes groupees le calculent quel que soit N
     * (ADR-L3-03) : la pagination elle-meme, en memoire sur ce jeu deja
     * borne, ne reintroduit aucun N+1.
     *
     * @param  list<array<string, mixed>>  $lignes
     * @return LengthAwarePaginator<int, array<string, mixed>>
     */
    private function paginerEnMemoire(array $lignes, Request $request): LengthAwarePaginator
    {
        $parPage = $this->parPage($request);
        $page = max(1, $request->integer('page', 1));
        $tranche = array_slice($lignes, ($page - 1) * $parPage, $parPage);

        return new LengthAwarePaginator(
            $tranche,
            count($lignes),
            $parPage,
            $page,
            ['path' => $request->url(), 'query' => $request->query()],
        );
    }
}
