<?php

namespace Modules\Pilotage\Services;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Modules\Core\Exceptions\ConflitDonnees;
use Modules\Core\Exceptions\DonneeInvalideMetier;
use Modules\Core\Models\Utilisateur;
use Modules\Pilotage\Models\CritereScoring;
use Modules\Pilotage\Models\GrilleScoring;

/**
 * RG-P06, EF-P4.1, EF-P4.2, ADR-L5-04 — activation d'une version BROUILLON
 * de grille de scoring. RG-P06 EST UNE CONTRAINTE DE SERVICE, VERIFIEE A
 * L'ACTIVATION, RENDUE DURABLE PAR L'IMMUABILITE DE LA VERSION ACTIVEE
 * (ADR-L5-03) : une fois passee, elle ne peut plus etre cassee.
 *
 * DANS UNE SEULE TRANSACTION : (1) refuse un critere sans option ou a
 * option UNIQUE (ADR-L5-04, lecture de l'architecte AMB-L5-05a — un critere
 * a une seule option ne discrimine rien et gonfle le plancher) ; (2) refuse
 * si somme des MAXIMA (par critere) <> 100 (422 'somme_maxima_invalide',
 * ecart nomme dans le message) ; (3) refuse si score_min (somme des
 * MINIMA) > 99 (422 'grille_degeneree') ; (4) ECRIT score_min — valeur
 * CALCULEE, jamais saisie ; (5) archive l'ancienne version active, active
 * la nouvelle.
 */
final class ActivationGrille
{
    private const CONTRAINTE_VERSION_ACTIVE_UNIQUE = 'uq_grille_scoring_actif';

    public function activer(GrilleScoring $grille, Utilisateur $auteur): GrilleScoring
    {
        try {
            return DB::transaction(fn (): GrilleScoring => $this->activerDansLaTransaction($grille, $auteur));
        } catch (QueryException $exception) {
            if ($this->estViolationVersionActiveUnique($exception)) {
                throw new ConflitDonnees(
                    'version_figee',
                    'Une autre version vient d\'etre activee pour cette filiale (ADR-L5-03).'
                );
            }

            throw $exception;
        }
    }

    private function activerDansLaTransaction(GrilleScoring $grille, Utilisateur $auteur): GrilleScoring
    {
        $criteres = $grille->criteres()->with('options')->orderBy('ordre')->get();

        $this->verifierAuMoinsUnCritere($criteres);
        $this->verifierChaqueCritereADeuxOptionsAuMoins($criteres);

        $sommeMax = $this->sommeParCritere($criteres, 'max');
        $sommeMin = $this->sommeParCritere($criteres, 'min');

        $this->verifierSommes($sommeMax, $sommeMin);

        $this->archiverLAncienneVersionActive($grille, $auteur);

        $grille->score_min = $sommeMin;
        $grille->statut = 'actif';
        $grille->date_effet = now();
        $grille->updated_by = $auteur->getKey();
        $grille->save();

        return $grille;
    }

    private function verifierSommes(int $sommeMax, int $sommeMin): void
    {
        if ($sommeMax !== 100) {
            throw new DonneeInvalideMetier(
                'somme_maxima_invalide',
                "La somme des options maximales vaut {$sommeMax}, elle doit valoir exactement 100."
            );
        }

        if ($sommeMin > 99) {
            throw new DonneeInvalideMetier(
                'grille_degeneree',
                "La somme des options minimales vaut {$sommeMin} : une grille activee doit rester sous 100."
            );
        }
    }

    private function archiverLAncienneVersionActive(GrilleScoring $grille, Utilisateur $auteur): void
    {
        $ancienneActive = GrilleScoring::query()
            ->where('filiale_id', $grille->filiale_id)
            ->where('statut', 'actif')
            ->first();

        if ($ancienneActive === null) {
            return;
        }

        $ancienneActive->statut = 'archive';
        $ancienneActive->updated_by = $auteur->getKey();
        $ancienneActive->save();
    }

    /**
     * @param  Collection<int, CritereScoring>  $criteres
     */
    private function verifierAuMoinsUnCritere(Collection $criteres): void
    {
        if ($criteres->isEmpty()) {
            throw new DonneeInvalideMetier(
                'somme_maxima_invalide',
                'Une grille de scoring doit compter au moins un critere.'
            );
        }
    }

    /**
     * ADR-L5-04 point (2), AMB-L5-05a — lecture de l'architecte, non ecrite
     * dans le CDC : un critere sans option ou a option UNIQUE ne discrimine
     * rien et gonfle mecaniquement le plancher score_min sans jamais
     * recompenser un progres.
     *
     * CODE : l'ADR ne nomme pas explicitement le code de CE point precis
     * (seuls (3) et (4) sont nommes). 'critere_non_renseigne' est repris
     * de la liste FERMEE d'API-L5 (« un critere sans option ») plutot que
     * d'en inventer un nouveau — extension assumee de « sans option » a
     * « sans option suffisante », signalee au rapport de livraison.
     *
     * @param  Collection<int, CritereScoring>  $criteres
     */
    private function verifierChaqueCritereADeuxOptionsAuMoins(Collection $criteres): void
    {
        foreach ($criteres as $critere) {
            if ($critere->options->count() < 2) {
                throw new DonneeInvalideMetier(
                    'critere_non_renseigne',
                    "Le critere « {$critere->libelle} » doit porter au moins deux options (ADR-L5-04)."
                );
            }
        }
    }

    /**
     * @param  Collection<int, CritereScoring>  $criteres
     */
    private function sommeParCritere(Collection $criteres, string $agregat): int
    {
        $somme = 0;

        foreach ($criteres as $critere) {
            $points = $critere->options->pluck('points');

            $somme += $agregat === 'max' ? (int) $points->max() : (int) $points->min();
        }

        return $somme;
    }

    private function estViolationVersionActiveUnique(QueryException $exception): bool
    {
        return in_array((string) ($exception->errorInfo[0] ?? $exception->getCode()), ['23505', '23000'], true)
            && str_contains($exception->getMessage(), self::CONTRAINTE_VERSION_ACTIVE_UNIQUE);
    }
}
