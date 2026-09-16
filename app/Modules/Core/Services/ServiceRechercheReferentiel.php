<?php

namespace Modules\Core\Services;

use Illuminate\Pagination\LengthAwarePaginator;
use Modules\Core\Models\Referentiel;

/**
 * API-L1 GET /referentiels/{ressource} — parametres actif / compte_rdv
 * (EF-2.1 a EF-2.5, US-17).
 *
 * NOUVEAU en mission S4c (couche HTTP), meme raison que
 * Modules\Core\Services\ServiceRechercheUtilisateur :
 * Modules\Core\Services\ServiceReferentiel::liste() (livre, non modifie)
 * ne prend qu'un $parPage. Le tri (ordre, libelle) est repris a l'identique
 * de ServiceReferentiel::liste() pour rester la MEME liste, filtree.
 *
 * @template TReferentiel of Referentiel
 */
class ServiceRechercheReferentiel
{
    /**
     * @param  class-string<TReferentiel>  $modele
     * @return LengthAwarePaginator<int, TReferentiel>
     */
    public function liste(string $modele, ?bool $actif, ?bool $compteRdv, int $parPage = 25): LengthAwarePaginator
    {
        $requete = $modele::query();

        if ($actif !== null) {
            $requete->where('actif', $actif);
        }

        if ($compteRdv !== null) {
            $requete->where('compte_rdv', $compteRdv);
        }

        /** @var LengthAwarePaginator<int, TReferentiel> $page */
        $page = $requete->orderBy('ordre')->orderBy('libelle')->paginate($parPage);

        return $page;
    }
}
