<?php

namespace Modules\Core\Services;

use Illuminate\Pagination\LengthAwarePaginator;
use Modules\Core\Models\FonctionDecisionnelle;
use Modules\Core\Models\OrigineContact;
use Modules\Core\Models\Referentiel;
use Modules\Core\Models\TypeActivite;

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
 * Ecran 90 « Parametrage de la filiale › Types d'activite » : pour
 * Modules\Core\Models\TypeActivite SEUL, la liste charge en plus le compte
 * derive d'activites (withCount('activites') -> activites_count, projete
 * par Modules\Core\Http\Resources\ElementReferentielResource en
 * nb_activites). UN SEUL COUNT agregat par page, jamais une requete par
 * ligne (pas de N+1) ; les deux autres referentiels sans compte derive
 * (categorie_solution, motif_perte) n'ont aucune relation de ce type et ne
 * sont donc pas concernes par un withCount.
 *
 * Ecran 91 « Parametrage de la filiale › Fonctions decisionnelles » : meme
 * principe, pour Modules\Core\Models\FonctionDecisionnelle SEUL, avec le
 * compte derive de contacts (withCount('contacts') -> contacts_count,
 * projete en nb_contacts).
 *
 * Ecran 92 « Parametrage de la filiale › Origines de contact » : meme
 * principe encore, pour Modules\Core\Models\OrigineContact SEUL, avec le
 * compte derive de pistes (withCount('pistes') -> pistes_count, projete en
 * nb_pistes) — source core_piste.origine_contact_id, jamais core_contact
 * malgre le nom de la table (voir Modules\Core\Models\OrigineContact
 * ::pistes()).
 *
 * Volontairement PAS de point d'extension generique (ex. une methode
 * statique relationsUtilisation() sur Referentiel) : un if explicite par
 * modele, symetrique aux deux premiers, reste le plus simple a lire et a
 * auditer pour seulement trois cas sur cinq referentiels ; il evite aussi
 * de faire porter aux deux autres referentiels (qui n'ont besoin d'aucune
 * relation ici) un contrat de methode qu'ils n'utiliseraient jamais.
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

        if (is_a($modele, TypeActivite::class, true)) {
            $requete->withCount('activites');
        }

        if (is_a($modele, FonctionDecisionnelle::class, true)) {
            $requete->withCount('contacts');
        }

        if (is_a($modele, OrigineContact::class, true)) {
            $requete->withCount('pistes');
        }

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
