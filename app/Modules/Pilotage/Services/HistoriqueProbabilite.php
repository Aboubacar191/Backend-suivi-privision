<?php

namespace Modules\Pilotage\Services;

use Modules\Pilotage\Models\ProbabiliteHistorique;

/**
 * EF-P5.7, ADR-L5-05 — SEUL ECRIVAIN de l'historique de probabilite de tout
 * le projet (seuils_qualite.ecrivains_de_probabilite_historique = 1,
 * conventions.strategie_tests.tests_de_regles_sans_filet_en_base). Aucun
 * autre Service, aucun Listener, aucun controleur n'y insere directement.
 *
 * Upsert sur la CLE NATURELLE (piste_id, declencheur, date), ou date est LA
 * DATE METIER TRANSPORTEE PAR L'EVENEMENT — jamais now(). Un rejeu de file
 * (tries = 5, ADR-L5-05) reproduit la meme cle et met a jour la meme ligne :
 * cinq tentatives produisent une ligne, pas cinq (idempotence).
 *
 * Appele UNIQUEMENT par les trois ecouteurs de Modules\Pilotage\Listeners
 * qui persistent : MajValeurPiste, EnregistrerCaSigne, SortirDuPipeline.
 */
final class HistoriqueProbabilite
{
    /**
     * RG-P08, RG-P09, RG-P11, RG-P15, EF-P5.7 — champs de la ligne
     * d'historique, tous DERIVES par l'appelant (jamais recalcules ici : ce
     * service persiste, il ne decide rien).
     */
    public function enregistrer(
        int $filialeId,
        int $pisteId,
        string $date,
        string $probabilite,
        ?int $score,
        int $valeurPiste,
        int $caPondere,
        string $declencheur,
        ?int $auteurId,
    ): ProbabiliteHistorique {
        return ProbabiliteHistorique::query()->updateOrCreate(
            [
                'piste_id' => $pisteId,
                'declencheur' => $declencheur,
                'date' => $date,
            ],
            [
                'filiale_id' => $filialeId,
                'probabilite' => $probabilite,
                'score' => $score,
                'valeur_piste' => $valeurPiste,
                'ca_pondere' => $caPondere,
                'created_by' => $auteurId,
                'updated_by' => $auteurId,
            ],
        );
    }

    /**
     * ADR-L5-01, standards.probabilites.arrondi — ca_pondere =
     * intdiv(valeur_piste x probabilite_e4 + 5000, 10000), arrondi au demi
     * superieur, arithmetique ENTIERE, jamais de flottant intermediaire.
     */
    public static function caPondere(int $valeurPiste, string $probabilite): int
    {
        $probabiliteE4 = CalculProbabilite::enDixMilliemes($probabilite);

        return intdiv($valeurPiste * $probabiliteE4 + 5000, 10000);
    }
}
