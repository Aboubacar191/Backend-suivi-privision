<?php

namespace Modules\Pilotage\Services;

use Modules\Core\Exceptions\DonneeInvalideMetier;
use Modules\Core\Models\Piste;
use Modules\Pilotage\Models\EntreePipeline;
use Modules\Pilotage\Models\Evaluation;

/**
 * RG-P08, RG-P09 — docs/calculs.md § 1, ADR-L5-01. Calcule la probabilite
 * ajustee d'une piste. NE PUBLIE RIEN, N'ECRIT RIEN, NE DECIDE RIEN : il
 * calcule.
 *
 * ADR-L5-01 IMPOSE TROIS REPRESENTATIONS, UNE PAR USAGE : `int` en
 * DIX-MILLIEMES (0..10000) CONFINE A CETTE CLASSE pour le calcul ;
 * `string` a QUATRE DECIMALES ('0.5797') aux frontieres — c'est ce que
 * cette classe rend ; `decimal(5,4)` en base. `float`, `double`, `round()`,
 * `floatval()` et les casts Eloquent 'float'/'double'/'decimal:x' sont
 * INTERDITS sur toute probabilite.
 *
 * docs/tests.md § 1 fixe SIX valeurs de reference qui sont un CONTRAT,
 * jamais ajustees pour faire passer du code.
 */
final class CalculProbabilite
{
    /**
     * RG-P08 — forme unitaire. Delegue a la forme groupee pour n'avoir
     * qu'une seule implementation de la regle.
     */
    public function pourPiste(int $pisteId): ?string
    {
        return $this->pourPistes([$pisteId])[$pisteId] ?? null;
    }

    /**
     * RG-P08, ADR-L5-08 — forme groupee, ANTI N+1 : charge en un nombre
     * constant de requetes les pistes, leurs entrees au pipeline et leurs
     * dernieres evaluations (avec la grille associee), quel que soit le
     * nombre de pistes demandees.
     *
     * @param  list<int>  $pisteIds
     * @return array<int, string|null>
     */
    public function pourPistes(array $pisteIds): array
    {
        if ($pisteIds === []) {
            return [];
        }

        $pistes = Piste::query()->whereIn('id', $pisteIds)->get()->keyBy('id');

        $entrees = EntreePipeline::query()
            ->whereIn('piste_id', $pisteIds)
            ->get()
            ->keyBy('piste_id');

        $dernieresEvaluations = Evaluation::query()
            ->whereIn('piste_id', $pisteIds)
            ->with('grille')
            ->orderByDesc('date')
            ->orderByDesc('id')
            ->get()
            ->groupBy('piste_id')
            ->map(static fn ($evaluations) => $evaluations->first());

        $resultat = [];

        foreach ($pisteIds as $pisteId) {
            $piste = $pistes->get($pisteId);

            $resultat[$pisteId] = $piste === null
                ? null
                : $this->calculerPourPiste($piste, $entrees->get($pisteId), $dernieresEvaluations->get($pisteId));
        }

        return $resultat;
    }

    /**
     * RG-P08, RG-P09 — docs/calculs.md § 1. ALGORITHME IMPOSE PAR
     * ADR-L5-01, reproduit tel quel : statut de la piste d'abord (RG-P09),
     * puis entree au pipeline, puis derniere evaluation.
     */
    private function calculerPourPiste(Piste $piste, ?EntreePipeline $entree, ?Evaluation $evaluation): ?string
    {
        if ($piste->statut === 'gagnee') {
            return '1.0000';
        }

        if (in_array($piste->statut, ['perdue', 'abandonnee'], true)) {
            return '0.0000';
        }

        if ($entree === null) {
            return null;
        }

        if ($evaluation === null) {
            return $entree->probabilite_base;
        }

        return $this->ajuster($entree, $evaluation);
    }

    /**
     * RG-P08 — ALGORITHME IMPOSE PAR ADR-L5-01, reproduit tel quel :
     *   D = 100 - score_min
     *   D <= 0                -> plafond (grille degeneree, ADR-L5-04)
     *   score <= score_min    -> base (bornage bas)
     *   sinon N = base_e4·D + (plafond_e4 - base_e4)·(score - score_min)
     *        resultat = intdiv(2N + D, 2D)
     */
    private function ajuster(EntreePipeline $entree, Evaluation $evaluation): string
    {
        $score = $evaluation->score;

        if ($score < 0 || $score > 100) {
            throw new DonneeInvalideMetier(
                'score_hors_bornes',
                "Le score {$score} est hors des bornes 0..100 (RG-P08)."
            );
        }

        $scoreMin = $evaluation->grille->score_min;
        $d = 100 - $scoreMin;

        if ($d <= 0) {
            return $entree->plafond;
        }

        if ($score <= $scoreMin) {
            return $entree->probabilite_base;
        }

        $baseE4 = self::enDixMilliemes($entree->probabilite_base);
        $plafondE4 = self::enDixMilliemes($entree->plafond);

        $n = $baseE4 * $d + ($plafondE4 - $baseE4) * ($score - $scoreMin);

        return self::enDecimal(intdiv(2 * $n + $d, 2 * $d));
    }

    /**
     * ADR-L5-01 — UNIQUE conversion chaine -> entier de tout le module.
     * Parse par expression reguliere, N'APPELLE JAMAIS floatval().
     */
    public static function enDixMilliemes(string $decimal): int
    {
        if (preg_match('/^\d\.\d{4}$/', $decimal) !== 1) {
            throw new DonneeInvalideMetier(
                'format_probabilite_invalide',
                "La probabilite '{$decimal}' ne respecte pas le format attendu a quatre decimales (RG-P08)."
            );
        }

        [$entier, $fraction] = explode('.', $decimal);

        return ((int) $entier) * 10000 + (int) $fraction;
    }

    /**
     * ADR-L5-01 — UNIQUE conversion entier -> chaine de tout le module.
     */
    public static function enDecimal(int $dixMillemes): string
    {
        return sprintf('%d.%04d', intdiv($dixMillemes, 10000), $dixMillemes % 10000);
    }
}
