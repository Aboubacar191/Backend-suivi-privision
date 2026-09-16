<?php

namespace Modules\Core\Http\Controllers\Concerns;

use Modules\Core\Models\Utilisateur;

/**
 * API-L1 EcritureElementReferentiel.filiale_id — « Facultatif : renseigne
 * par defaut a partir du contexte ». Le contexte est SANS AMBIGUITE quand
 * filialesAutorisees() (deja retrecie par Modules\Core\Http\Middleware\ContexteFiliale
 * pour les roles multi-filiale porteurs de X-Filiale-Id, ADR-L1-03) ne
 * contient qu'UNE SEULE filiale : c'est alors, et alors seulement, la
 * filiale par defaut. Sinon (perimetre vide ou multiple sans en-tete de
 * restriction), aucune filiale ne peut etre devinee : l'appelant doit la
 * fournir explicitement.
 */
trait ResoutFilialeContexte
{
    protected function filialeContexteUnique(Utilisateur $utilisateur): ?int
    {
        $perimetre = $utilisateur->filialesAutorisees();

        return count($perimetre) === 1 ? $perimetre[0] : null;
    }
}
