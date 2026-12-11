<?php

namespace Modules\Suivi\Services;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Modules\Core\Exceptions\ConflitDonnees;
use Modules\Core\Models\Piste;
use Modules\Core\Models\Tiers;
use Modules\Core\Models\Utilisateur;
use Modules\Core\Services\AffectationPiste;
use Modules\Suivi\Models\AffectationCompte as AffectationCompteModele;

/**
 * ARCHI-L3 § ADR-L3-05 — RG-27 (un seul titulaire ACTIF par tiers, verrouille
 * par l'index unique partiel uq_affectation_compte_titulaire_actif) et RG-28
 * (objectif et echeance obligatoires, portes EN BASE).
 */
class AffectationCompte
{
    private const CONTRAINTE_TITULAIRE_UNIQUE = 'uq_affectation_compte_titulaire_actif';

    public function __construct(private readonly AffectationPiste $affectationPiste) {}

    /**
     * ADR-L3-05 point 1 — creation EN LOT, ATOMIQUE : tout ou rien. Si l'un
     * des tiers viole RG-27, AUCUNE affectation du lot n'est creee.
     *
     * @param  list<int>  $tiersIds
     * @return list<AffectationCompteModele>
     */
    public function affecter(
        array $tiersIds,
        Utilisateur $commercial,
        Utilisateur $auteur,
        string $objectif,
        string $echeance,
        ?int $montantPotentiel = null,
        string $priorite = 'normale',
        ?string $consignes = null,
    ): array {
        return DB::transaction(function () use ($tiersIds, $commercial, $auteur, $objectif, $echeance, $montantPotentiel, $priorite, $consignes): array {
            $creees = [];

            foreach ($tiersIds as $tiersId) {
                $creees[] = $this->creerUneLigne($tiersId, $commercial, $auteur, $objectif, $echeance, $montantPotentiel, $priorite, $consignes);
            }

            return $creees;
        });
    }

    /**
     * ADR-L3-05 point 3 — REAFFECTER = CLOTURER PUIS CREER, dans UNE
     * transaction. AUCUN UPDATE de commercial_id sur la ligne existante
     * (RG-22) : la ligne courante passe en statut 'reaffectee', une nouvelle
     * ligne nait pour le commercial entrant.
     *
     * point 4 — transferer_pistes APPELLE Core\Services\AffectationPiste,
     * n'ecrit JAMAIS dans core_affectation_piste en direct.
     */
    public function reaffecter(
        AffectationCompteModele $actuelle,
        Utilisateur $nouveauCommercial,
        Utilisateur $auteur,
        bool $transfererPistes,
        ?string $motif = null,
    ): AffectationCompteModele {
        return DB::transaction(function () use ($actuelle, $nouveauCommercial, $auteur, $transfererPistes, $motif): AffectationCompteModele {
            $this->garantirNonTerminale($actuelle);

            $actuelle->statut = 'reaffectee';
            $actuelle->motif_cloture = $motif;
            $actuelle->cloture_at = now();
            $actuelle->updated_by = $auteur->getKey();
            $actuelle->save();

            $nouvelle = $this->creerUneLigne(
                $actuelle->tiers_id,
                $nouveauCommercial,
                $auteur,
                $actuelle->objectif,
                $actuelle->echeance->toDateString(),
                $actuelle->montant_potentiel,
                $actuelle->priorite,
                $actuelle->consignes,
            );

            if ($transfererPistes) {
                foreach (Piste::query()->where('tiers_id', $actuelle->tiers_id)->where('archive', false)->get() as $piste) {
                    $this->affectationPiste->definirPorteur($piste, $nouveauCommercial, $auteur, $motif);
                }
            }

            return $nouvelle;
        });
    }

    /**
     * ADR-L3-05 — sortie par statut, jamais de suppression physique (RG-22).
     */
    public function cloturer(AffectationCompteModele $affectation, string $resultat, Utilisateur $auteur, ?string $motif = null): AffectationCompteModele
    {
        $this->garantirNonTerminale($affectation);

        $affectation->statut = $resultat;
        $affectation->motif_cloture = $motif;
        $affectation->cloture_at = now();
        $affectation->updated_by = $auteur->getKey();
        $affectation->save();

        return $affectation;
    }

    private function creerUneLigne(
        int $tiersId,
        Utilisateur $commercial,
        Utilisateur $auteur,
        string $objectif,
        string $echeance,
        ?int $montantPotentiel,
        string $priorite,
        ?string $consignes,
    ): AffectationCompteModele {
        try {
            $tiers = Tiers::query()->findOrFail($tiersId);

            return AffectationCompteModele::query()->create([
                'filiale_id' => $tiers->filiale_id,
                'tiers_id' => $tiersId,
                'commercial_id' => $commercial->getKey(),
                'affecte_par' => $auteur->getKey(),
                'objectif' => $objectif,
                'montant_potentiel' => $montantPotentiel,
                'echeance' => $echeance,
                'priorite' => $priorite,
                'consignes' => $consignes,
                'statut' => 'affectee',
                'created_by' => $auteur->getKey(),
                'updated_by' => $auteur->getKey(),
            ]);
        } catch (QueryException $exception) {
            if ($this->estViolationTitulaireUnique($exception)) {
                throw new ConflitDonnees(
                    'compte_deja_detenu',
                    "Le tiers #{$tiersId} a deja un titulaire actif (RG-27)."
                );
            }

            throw $exception;
        }
    }

    private function garantirNonTerminale(AffectationCompteModele $affectation): void
    {
        if (in_array($affectation->statut, AffectationCompteModele::STATUTS_TERMINAUX, true)) {
            throw new ConflitDonnees('affectation_deja_cloturee', 'Cette affectation est deja cloturee ou reaffectee.');
        }
    }

    private function estViolationTitulaireUnique(QueryException $exception): bool
    {
        return in_array((string) ($exception->errorInfo[0] ?? $exception->getCode()), ['23505', '23000'], true)
            && str_contains($exception->getMessage(), self::CONTRAINTE_TITULAIRE_UNIQUE);
    }
}
