<?php

namespace Modules\Suivi\Services;

use Modules\Core\Contracts\FournisseurComptesDetenus;
use Modules\Core\Models\Scopes\FiltragePerimetreFiliale;
use Modules\Suivi\Models\AffectationCompte;

/**
 * ARCHI-L3 § ADR-L3-07 — RG-23, volet « titulaire de comptes ». Remplace la
 * liaison de repli posee en L1 (Modules\Core\Services\Repli\
 * ComptesDetenusIndisponibles) des lors que suivi_affectation_compte existe.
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

    /**
     * Audit du 2026-12-08 — RG-27 : un seul titulaire ACTIF par tiers
     * (index unique partiel). MEME DEROGATION au Global Scope de filiale
     * que comptesDetenusPar() ci-dessus et MEME MOTIF : cette methode
     * alimente Modules\Core\Policies\TiersPolicy, qui doit pouvoir repondre
     * correctement meme si l'appelant (le commercial verifie) n'est pas
     * dans la filiale courante du contexte de la requete (jamais le cas en
     * pratique, mais la question posee ici est « qui detient CE tiers »,
     * independante de tout perimetre d'affichage).
     */
    public function estTitulaireActuel(int $utilisateurId, int $tiersId): ?bool
    {
        return AffectationCompte::query()
            ->withoutGlobalScope(FiltragePerimetreFiliale::class)
            ->actives()
            ->where('commercial_id', $utilisateurId)
            ->where('tiers_id', $tiersId)
            ->exists();
    }

    /**
     * Audit du 2026-12-08 — MEME DEROGATION et MEME MOTIF que
     * estTitulaireActuel() ci-dessus : alimente la branche
     * 'responsable_commercial' des memes methodes de TiersPolicy.
     */
    public function estDetenuParEquipe(int $equipeId, int $tiersId): ?bool
    {
        return AffectationCompte::query()
            ->withoutGlobalScope(FiltragePerimetreFiliale::class)
            ->actives()
            ->where('tiers_id', $tiersId)
            ->whereHas('commercial', fn ($requete) => $requete->where('equipe_id', $equipeId))
            ->exists();
    }
}
