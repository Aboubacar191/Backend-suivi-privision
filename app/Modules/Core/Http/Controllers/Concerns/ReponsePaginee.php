<?php

namespace Modules\Core\Http\Controllers\Concerns;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Pagination\LengthAwarePaginator;

/**
 * ARCHI-L1 § standards.enveloppe_liste — { data: [...], meta: { page,
 * par_page, total, total_pages } }, UNE seule forme pour toute l'API. Toute
 * sortie passe par une Resource (CLAUDE.md § 4) : chaque element de data()
 * est projete par la classe de Resource fournie, jamais l'entite brute.
 */
trait ReponsePaginee
{
    /**
     * @param  LengthAwarePaginator<int, mixed>  $page
     * @param  class-string<JsonResource>  $resourceClass
     */
    protected function paginee(LengthAwarePaginator $page, string $resourceClass, Request $request): JsonResponse
    {
        return response()->json([
            'data' => collect($page->items())
                ->map(fn (mixed $element): array => (new $resourceClass($element))->toArray($request))
                ->values()
                ->all(),
            'meta' => [
                'page' => $page->currentPage(),
                'par_page' => $page->perPage(),
                'total' => $page->total(),
                'total_pages' => $page->lastPage(),
            ],
        ]);
    }

    /**
     * ARCHI-L1 § standards.pagination — defaut 25, maximum 100, jamais
     * rejete (une valeur superieure est RAMENEE a 100, jamais un 422).
     */
    protected function parPage(Request $request): int
    {
        $parPage = (int) $request->query('par_page', 25);

        if ($parPage < 1) {
            return 25;
        }

        return min($parPage, 100);
    }
}
