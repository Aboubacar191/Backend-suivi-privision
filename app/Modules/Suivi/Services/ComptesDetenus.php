<?php

namespace Modules\Suivi\Services;

use Modules\Core\Contracts\FournisseurComptesDetenus;
use Modules\Core\Models\Scopes\FiltragePerimetreFiliale;
use Modules\Suivi\Models\AffectationCompte;

/**
 * ARCHI-L3 § ADR-L3-07 — RG-23, volet « titulaire de comptes ». Remplace la
 * liaison de repli posee en L1 (Modules\Core\Services\Repli\
 * ComptesDetenusIndisponibles) des lors que suivi.affectation_compte existe.
 *
 * « TITULAIRE » se definit EXACTEMENT comme dans RG-27 : une ligne dont le
 * statut appartient a AffectationCompte::STATUTS_ACTIFS (scope actives()).
 */
class ComptesDetenus implements FournisseurComptesDetenus
{
    /**
     * SEULE DEROGATION au Global Scope de filiale de tout le module suivi
     * (seuils_qualite.occurrences_de_withoutGlobalScope_dans_suivi = 1) : la
     * desactivation d'un utilisateur est une operation D'ADMINISTRATION qui
     * doit compter TOUS les comptes detenus, y compris dans une filiale que
     * l'auteur de la desactivation ne supervise pas. Un comptage filtre par
     * perimetre rendrait zero et AUTORISERAIT la desactivation — le
     * contraire du but de RG-23. Ne rend QU'UN NOMBRE : aucune ligne, aucun
     * identifiant de tiers ne franchit la frontiere de filiale.
     */
    public function comptesDetenusPar(int $utilisateurId): ?int
    {
        return AffectationCompte::query()
            ->withoutGlobalScope(FiltragePerimetreFiliale::class)
            ->actives()
            ->where('commercial_id', $utilisateurId)
            ->count();
    }
}
