<?php

namespace Modules\Pilotage\Policies;

use Modules\Core\Models\Piste;
use Modules\Core\Models\Utilisateur;
use Modules\Core\Policies\Concerns\RolesCumules;
use Modules\Pilotage\Models\EntreePipeline;

/**
 * ARCHI-L5 § ADR-L5-07 — squelette IMPOSE, sans amenagement. Famille
 * OBJETS DE PISTE : le droit derive de $entree->piste (chargee par
 * ANTICIPATION par l'appelant, jamais requetee ici — deux_mecanismes_jamais_un_seul).
 *
 * Matrice CDC Pilocom § 9 : commercial C et L SEULEMENT SUR LES SIENNES
 * (aucune branche 'commercial' sur update() — le corps de PATCH
 * ligne_offre_id/montant_estime n'est pas un pouvoir du commercial) ;
 * correction de la base = M (motivee) pour responsable_commercial et
 * dg_filiale SEULEMENT (EF-P3.6, methode dediee corrigerBase) ;
 * dirigeant_groupe = L (perimetre) partout, donc AUCUNE branche sur
 * update()/corrigerBase() (RG-P01, RG-06) ; admin_groupe tiret partout.
 *
 * AUCUNE methode delete/supprimer : aucune route DELETE sur une entree au
 * pipeline (RG-P20, CLAUDE.md regle 4).
 */
class EntreePipelinePolicy
{
    public function viewAny(Utilisateur $utilisateur): bool
    {
        return RolesCumules::unAuMoins($utilisateur, fn (string $role): bool => match ($role) {
            'commercial', 'responsable_commercial', 'dg_filiale', 'dirigeant_groupe', 'admin_groupe' => true,
            default => false,
        });
    }

    public function view(Utilisateur $utilisateur, EntreePipeline $entree): bool
    {
        return RolesCumules::unAuMoins($utilisateur, fn (string $role): bool => match ($role) {
            'commercial' => $entree->piste->estIntervenantActif($utilisateur),
            'responsable_commercial' => $entree->piste->releveDeLequipe($utilisateur->equipe_id),
            'dg_filiale' => $utilisateur->filiale_id !== null && $utilisateur->filiale_id === $entree->filiale_id,
            'dirigeant_groupe' => $utilisateur->superviseFiliale($entree->filiale_id),
            'admin_groupe' => false,
            default => false,
        });
    }

    /**
     * RG-P03 — ouverture de l'entree au pipeline d'UNE piste donnee (la
     * piste n'existe pas encore comme entree_pipeline : c'est elle, pas
     * l'entree, qui porte le droit — Laravel Gate::authorize('create',
     * [EntreePipeline::class, $piste])).
     */
    public function create(Utilisateur $utilisateur, Piste $piste): bool
    {
        return RolesCumules::unAuMoins($utilisateur, fn (string $role): bool => match ($role) {
            'commercial' => $piste->estIntervenantActif($utilisateur),
            'responsable_commercial' => $piste->releveDeLequipe($utilisateur->equipe_id),
            'dg_filiale' => $utilisateur->filiale_id !== null && $utilisateur->filiale_id === $piste->filiale_id,
            'admin_groupe' => false,
            default => false,
        });
    }

    /**
     * RG-P02, EF-P5.3 — ligne_offre_id et montant_estime SEULEMENT (le gel
     * des autres colonnes est ADR-L5-02, pas une affaire d'autorisation).
     * AUCUNE branche 'commercial' : la matrice ne lui donne que C et L sur
     * l'entree, pas M.
     */
    public function update(Utilisateur $utilisateur, EntreePipeline $entree): bool
    {
        return RolesCumules::unAuMoins($utilisateur, fn (string $role): bool => match ($role) {
            'responsable_commercial' => $entree->piste->releveDeLequipe($utilisateur->equipe_id),
            'dg_filiale' => $utilisateur->filiale_id !== null && $utilisateur->filiale_id === $entree->filiale_id,
            'admin_groupe' => false,
            default => false,
        });
    }

    /**
     * EF-P3.6 — UNIQUE derogation au gel de RG-P04. Responsable commercial
     * et DG SEULEMENT (matrice : M motivee) — ni 'commercial' (L seule sur
     * ce point precis), ni 'dirigeant_groupe' (L perimetre, jamais M).
     */
    public function corrigerBase(Utilisateur $utilisateur, EntreePipeline $entree): bool
    {
        return RolesCumules::unAuMoins($utilisateur, fn (string $role): bool => match ($role) {
            'responsable_commercial' => $entree->piste->releveDeLequipe($utilisateur->equipe_id),
            'dg_filiale' => $utilisateur->filiale_id !== null && $utilisateur->filiale_id === $entree->filiale_id,
            'admin_groupe' => false,
            default => false,
        });
    }
}
