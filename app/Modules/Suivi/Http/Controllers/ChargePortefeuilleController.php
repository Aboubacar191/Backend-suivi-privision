<?php

namespace Modules\Suivi\Http\Controllers;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Modules\Core\Http\Controllers\ControllerAbstrait;
use Modules\Core\Models\Utilisateur;
use Modules\Core\Policies\Concerns\RolesCumules;
use Modules\Suivi\Http\Resources\LigneChargePortefeuilleResource;
use Modules\Suivi\Http\Resources\LigneCompteNonTravailleResource;
use Modules\Suivi\Services\ChargePortefeuille;

/**
 * API-L3 tag Portefeuilles — GET /suivi/portefeuilles/charge (ARB-L3-03).
 * Controleur MINCE : delegue le CALCUL a
 * Modules\Suivi\Services\ChargePortefeuille::pourCommerciaux() (deja livre),
 * UNE SEULE requete groupee par table source, jamais une requete par ligne.
 *
 * CORRECTIF (mission BACKEND-L3c2, CLAUDE.md § 3) — CE CONTROLEUR PORTAIT
 * SON AUTORISATION LUI-MEME (RolesCumules appele directement, une
 * AuthorizationException levee a la main), exactement la faute qui a
 * produit BUG-L1-14 sur PistePolicy : une regle de droit ecrite hors du
 * seul endroit ou on la relit. L'autorisation passe desormais par
 * Modules\Suivi\Policies\ChargePortefeuillePolicy::viewAny, enregistree sur
 * la classe de SERVICE (Gate::policy(ChargePortefeuille::class, ...) dans
 * SuiviServiceProvider) faute de modele Eloquent dedie a cette vue agregee.
 * COMPORTEMENT OBSERVABLE INCHANGE : memes roles autorises (y compris
 * admin_groupe, qui obtient ensuite une page VIDE via
 * requeteCommerciauxVisibles(), jamais un refus — API-L3 l'exige
 * explicitement), meme rendu { message, code: 'RG-06' } sur refus (meme
 * renderer AccessDeniedHttpException de bootstrap/app.php).
 */
class ChargePortefeuilleController extends ControllerAbstrait
{
    public function __construct(private readonly ChargePortefeuille $service) {}

    public function index(Request $request): JsonResponse
    {
        $utilisateur = $this->utilisateurCourant($request);

        $this->authorize('viewAny', ChargePortefeuille::class);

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
     * API-L3 tag Portefeuilles — GET /suivi/portefeuilles/comptes-non-
     * travailles (mission BACKEND-suivi, ecart maquette 42 second tableau
     * « Comptes non travailles », 12/10/2026). ENDPOINT ADDITIF : ne touche
     * RIEN a index() ci-dessus (meme controleur, methode separee), ni a
     * LigneChargePortefeuilleResource, ni au schema PageChargePortefeuille.
     *
     * MEME POLICY (ChargePortefeuillePolicy::viewAny, sur la classe de
     * service ChargePortefeuille, inchangee) ET MEME PERIMETRE DE
     * VISIBILITE que index() : requeteCommerciauxVisibles() est REUTILISEE
     * A L'IDENTIQUE, AUCUNE divergence possible entre les deux endpoints.
     *
     * Liste NOMMEE (contrairement a index(), qui ne rend qu'un COMPTEUR par
     * commercial) : Modules\Suivi\Services\ChargePortefeuille::
     * requeteComptesNonTravailles() construit LA requete (jointures,
     * seuil parametre par filiale, colonnes qualifiees), ce controleur ne
     * fait QUE l'executer et la paginer — AUCUNE regle metier ici
     * (ARCHI-L3 conventions).
     *
     * PAGINATION NATIVE SQL (ORDER BY affecte_depuis_le croissant, LIMIT/
     * OFFSET), PAS en memoire : a la difference de index(), le tri porte
     * ici sur une vraie colonne SQL (voir le docblock du service).
     */
    public function comptesNonTravailles(Request $request): JsonResponse
    {
        $utilisateur = $this->utilisateurCourant($request);

        $this->authorize('viewAny', ChargePortefeuille::class);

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

        /** @var list<int> $utilisateurIds */
        $utilisateurIds = $requeteCommerciaux->pluck('id')->all();

        $page = $this->service
            ->requeteComptesNonTravailles($utilisateurIds)
            ->paginate($this->parPage($request));

        return $this->paginee($page, LigneCompteNonTravailleResource::class, $request);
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
     * Modules\Suivi\Services\ChargePortefeuille, absente de core_utilisateur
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
