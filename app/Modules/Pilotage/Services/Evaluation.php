<?php

namespace Modules\Pilotage\Services;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Modules\Core\Exceptions\ConflitDonnees;
use Modules\Core\Exceptions\DonneeInvalideMetier;
use Modules\Core\Models\Piste;
use Modules\Core\Models\Utilisateur;
use Modules\Pilotage\Models\CritereScoring;
use Modules\Pilotage\Models\DetailEvaluation;
use Modules\Pilotage\Models\Evaluation as EvaluationModele;
use Modules\Pilotage\Models\GrilleScoring;

/**
 * EF-P4.4, EF-P4.9, RG-P20 — enregistre une evaluation contre la VERSION
 * ACTIVE de la grille de la filiale de la piste. Verifie qu'il y a
 * EXACTEMENT une option par critere de cette grille et que chaque option
 * appartient bien a son critere ET a la grille (contraintes de CHEMIN,
 * seuils_qualite.tests_de_regles_sans_filet_en_base — aucune table ne les
 * verifie). Copie les points, calcule le score, delegue l'historisation a
 * Pilotage\Services\HistoriqueProbabilite.
 *
 * N'AUTORISE NI MODIFICATION NI SUPPRESSION (RG-P20) : ce service n'expose
 * volontairement AUCUNE methode modifier()/supprimer().
 */
final class Evaluation
{
    public function __construct(
        private readonly HistoriqueProbabilite $historique,
        private readonly CalculProbabilite $calculProbabilite,
        private readonly ValeurPiste $valeurPiste,
    ) {}

    /**
     * @param  list<array{critere_id: int, option_id: int}>  $choix
     */
    public function enregistrer(
        Piste $piste,
        Utilisateur $auteur,
        array $choix,
        ?string $commentaire = null,
        ?int $activiteDeclenchanteId = null,
    ): EvaluationModele {
        $grille = GrilleScoring::query()
            ->where('filiale_id', $piste->filiale_id)
            ->where('statut', 'actif')
            ->first();

        if ($grille === null) {
            throw new ConflitDonnees(
                'aucune_grille_active',
                'Aucune grille de scoring active pour cette filiale (RG-P06).'
            );
        }

        $criteres = $grille->criteres()->with('options')->get();

        [$score, $details] = $this->verifierEtCalculer($criteres, $choix);

        return DB::transaction(fn (): EvaluationModele => $this->enregistrerDansLaTransaction(
            $piste,
            $auteur,
            $grille,
            $score,
            $details,
            $commentaire,
            $activiteDeclenchanteId,
        ));
    }

    /**
     * @param  list<array{critere_id: int, option_id: int, points: int}>  $details
     */
    private function enregistrerDansLaTransaction(
        Piste $piste,
        Utilisateur $auteur,
        GrilleScoring $grille,
        int $score,
        array $details,
        ?string $commentaire,
        ?int $activiteDeclenchanteId,
    ): EvaluationModele {
        $evaluation = EvaluationModele::query()->create([
            'filiale_id' => $piste->filiale_id,
            'piste_id' => $piste->getKey(),
            'grille_id' => $grille->getKey(),
            'activite_declenchante_id' => $activiteDeclenchanteId,
            'auteur_id' => $auteur->getKey(),
            'date' => now(),
            'score' => $score,
            'commentaire' => $commentaire,
            'created_by' => $auteur->getKey(),
            'updated_by' => $auteur->getKey(),
        ]);

        foreach ($details as $detail) {
            DetailEvaluation::query()->create([
                'filiale_id' => $piste->filiale_id,
                'evaluation_id' => $evaluation->getKey(),
                'critere_id' => $detail['critere_id'],
                'option_id' => $detail['option_id'],
                'points' => $detail['points'],
                'created_by' => $auteur->getKey(),
                'updated_by' => $auteur->getKey(),
            ]);
        }

        $this->historiserSiProbabiliteConnue($piste, $auteur, $evaluation, $score);

        return $evaluation;
    }

    private function historiserSiProbabiliteConnue(Piste $piste, Utilisateur $auteur, EvaluationModele $evaluation, int $score): void
    {
        $probabilite = $this->calculProbabilite->pourPiste($piste->getKey());

        if ($probabilite === null) {
            return;
        }

        $valeur = $this->valeurPiste->pourPiste($piste->getKey());

        $this->historique->enregistrer(
            filialeId: $piste->filiale_id,
            pisteId: $piste->getKey(),
            date: $evaluation->date->toDateString(),
            probabilite: $probabilite,
            score: $score,
            valeurPiste: $valeur,
            caPondere: HistoriqueProbabilite::caPondere($valeur, $probabilite),
            declencheur: 'evaluation',
            auteurId: $auteur->getKey(),
        );
    }

    /**
     * EF-P4.4 — exactement une option par critere de LA grille active :
     * un critere omis -> 422 'critere_non_renseigne' ; une option qui
     * n'appartient pas a son critere, ou un critere qui n'appartient pas a
     * cette grille -> 422 'option_hors_grille'.
     *
     * @param  Collection<int, CritereScoring>  $criteres
     * @param  list<array{critere_id: int, option_id: int}>  $choix
     * @return array{0: int, 1: list<array{critere_id: int, option_id: int, points: int}>}
     */
    private function verifierEtCalculer(Collection $criteres, array $choix): array
    {
        $criteresParId = $criteres->keyBy('id');

        $this->verifierTousLesCriteresRenseignes($criteres, $choix);

        [$score, $details] = $this->calculerScoreEtDetails($criteresParId, $choix);

        if ($score < 0 || $score > 100) {
            throw new DonneeInvalideMetier(
                'score_hors_bornes',
                "Le score {$score} est hors des bornes 0..100 (RG-P08)."
            );
        }

        return [$score, $details];
    }

    /**
     * @param  Collection<int, CritereScoring>  $criteres
     * @param  list<array{critere_id: int, option_id: int}>  $choix
     */
    private function verifierTousLesCriteresRenseignes(Collection $criteres, array $choix): void
    {
        $critereIdsChoisis = array_map(static fn (array $c): int => $c['critere_id'], $choix);

        foreach ($criteres as $critere) {
            if (! in_array($critere->getKey(), $critereIdsChoisis, true)) {
                throw new DonneeInvalideMetier(
                    'critere_non_renseigne',
                    "Le critere « {$critere->libelle} » n'a pas ete renseigne (EF-P4.4)."
                );
            }
        }
    }

    /**
     * @param  Collection<int, CritereScoring>  $criteresParId
     * @param  list<array{critere_id: int, option_id: int}>  $choix
     * @return array{0: int, 1: list<array{critere_id: int, option_id: int, points: int}>}
     */
    private function calculerScoreEtDetails(Collection $criteresParId, array $choix): array
    {
        $score = 0;
        $details = [];

        foreach ($choix as $ligne) {
            /** @var CritereScoring|null $critere */
            $critere = $criteresParId->get($ligne['critere_id']);

            if ($critere === null) {
                throw new DonneeInvalideMetier(
                    'option_hors_grille',
                    "Le critere #{$ligne['critere_id']} n'appartient pas a la grille active."
                );
            }

            $option = $critere->options->firstWhere('id', $ligne['option_id']);

            if ($option === null) {
                throw new DonneeInvalideMetier(
                    'option_hors_grille',
                    "L'option #{$ligne['option_id']} n'appartient pas au critere « {$critere->libelle} »."
                );
            }

            $details[] = [
                'critere_id' => $critere->getKey(),
                'option_id' => $option->getKey(),
                'points' => $option->points,
            ];

            $score += $option->points;
        }

        return [$score, $details];
    }
}
