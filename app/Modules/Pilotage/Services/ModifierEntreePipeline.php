<?php

namespace Modules\Pilotage\Services;

use Illuminate\Database\QueryException;
use Modules\Core\Exceptions\ConflitDonnees;
use Modules\Core\Exceptions\DonneeInvalideMetier;
use Modules\Core\Models\Devis;
use Modules\Core\Models\Utilisateur;
use Modules\Pilotage\Models\EntreePipeline;
use Modules\Pilotage\Models\LigneOffre;

/**
 * RG-P02, EF-P5.3, ADR-L5-02 — UNIQUE service autorise a modifier
 * ligne_offre_id et montant_estime d'une entree DEJA OUVERTE : les deux
 * SEULES colonnes librement modifiables du gel par colonne. Ne touche
 * JAMAIS bareme_id, etape_bareme_id, concurrence_a_entree, plafond,
 * date_entree ni probabilite_base (CorrectionProbabiliteBase, mission
 * separee du meme service, EF-P3.6).
 */
final class ModifierEntreePipeline
{
    private const CONTRAINTE_GEL = 'pilotage_entree_figee';

    /**
     * PISTES CLOSES : RG-P02 dit modifiable « tant que la piste n'est pas
     * close » — lecture de l'architecte : gagnee/perdue/abandonnee.
     */
    private const STATUTS_PISTE_CLOSE = ['gagnee', 'perdue', 'abandonnee'];

    public function modifier(
        EntreePipeline $entree,
        Utilisateur $auteur,
        ?int $ligneOffreId,
        ?int $montantEstime,
    ): EntreePipeline {
        if ($ligneOffreId !== null) {
            $this->appliquerLigneOffre($entree, $ligneOffreId);
        }

        if ($montantEstime !== null) {
            $this->appliquerMontantEstime($entree, $montantEstime);
        }

        $entree->updated_by = $auteur->getKey();

        try {
            $entree->save();
        } catch (QueryException $exception) {
            if (str_contains($exception->getMessage(), self::CONTRAINTE_GEL)) {
                throw new ConflitDonnees(
                    'entree_figee',
                    "Cette modification a ete refusee par le gel de l'entree (RG-P04)."
                );
            }

            throw $exception;
        }

        return $entree;
    }

    /**
     * RG-P02 — modifiable tant que la piste n'est pas close ; ligne active
     * de la meme filiale seulement.
     */
    private function appliquerLigneOffre(EntreePipeline $entree, int $ligneOffreId): void
    {
        if (in_array($entree->piste->statut, self::STATUTS_PISTE_CLOSE, true)) {
            throw new ConflitDonnees(
                'piste_close',
                "La piste #{$entree->piste_id} est close : la ligne d'offre principale n'est plus modifiable (RG-P02)."
            );
        }

        $ligneOffre = LigneOffre::query()->find($ligneOffreId);

        if ($ligneOffre === null || $ligneOffre->filiale_id !== $entree->filiale_id || ! $ligneOffre->actif) {
            throw new DonneeInvalideMetier(
                'ligne_offre_inactive',
                "La ligne d'offre #{$ligneOffreId} est inactive ou n'appartient pas a cette filiale (RG-P02)."
            );
        }

        $entree->ligne_offre_id = $ligneOffreId;
    }

    /**
     * EF-P5.3 — modifiable tant qu'aucune offre (devis 'emis' ou 'accepte')
     * n'existe sur la piste : des qu'un devis est emis, RG-P11 fait de la
     * valeur de piste le total du devis, modifier le montant estime ne
     * piloterait plus rien.
     */
    private function appliquerMontantEstime(EntreePipeline $entree, int $montantEstime): void
    {
        $offreEmise = Devis::query()
            ->where('piste_id', $entree->piste_id)
            ->whereIn('statut', ['emis', 'accepte'])
            ->exists();

        if ($offreEmise) {
            throw new ConflitDonnees(
                'offre_deja_emise',
                "Une offre a deja ete emise sur la piste #{$entree->piste_id} : le montant estime ne pilote plus le calcul (EF-P5.3)."
            );
        }

        $entree->montant_estime = $montantEstime;
    }
}
