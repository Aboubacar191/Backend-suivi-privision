<?php

namespace Modules\Pilotage\Services;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Modules\Core\Exceptions\ConflitDonnees;
use Modules\Core\Exceptions\DonneeInvalideMetier;
use Modules\Core\Models\Utilisateur;
use Modules\Pilotage\Models\BaremeEntree;
use Modules\Pilotage\Models\EtapeBareme;

/**
 * EF-P3.1, EF-P3.2, ADR-L5-03 — activation d'une version BROUILLON de
 * bareme d'entree. VERIFIE, DANS UNE SEULE TRANSACTION : au moins deux
 * etapes (ADR-L5-03 point 3, reverifiee ici en plus de la FormRequest), la
 * croissance des probabilites par rang, `sans_concurrence >=
 * avec_concurrence` sur chaque etape (EF-P3.2, contrainte MULTI-LIGNES,
 * hors de portee d'un CHECK). Archive l'ancienne version active, active la
 * nouvelle.
 *
 * NE RELIT JAMAIS aucune probabilite d'etape apres cette activation : seul
 * Pilotage\Services\EntreeAuPipeline lit etape_bareme
 * (seuils_qualite.lecteurs_de_probabilite_dans_etape_bareme = 1).
 */
final class ActivationBareme
{
    private const CONTRAINTE_VERSION_ACTIVE_UNIQUE = 'uq_bareme_entree_actif';

    /**
     * EF-P3.2, ADR-L5-03 — active $bareme (statut 'brouillon' -> 'actif'),
     * date_effet posee au jour de l'activation (ADR-L5-03 : jamais
     * differee), archive l'ancienne version 'actif' de la meme filiale s'il
     * en existe une.
     *
     * ADR-L5-03 point (2) — deux activations concurrentes sur la meme
     * filiale : l'index unique partiel uq_bareme_entree_actif tranche EN
     * BASE ; la seconde est traduite en 409 'version_figee', JAMAIS un 500
     * (meme patron que Suivi\Services\AffectationCompte::creerUneLigne).
     */
    public function activer(BaremeEntree $bareme, Utilisateur $auteur): BaremeEntree
    {
        try {
            return DB::transaction(function () use ($bareme, $auteur): BaremeEntree {
                $etapes = $bareme->etapes()->orderBy('rang')->get();

                $this->verifierAuMoinsDeuxEtapes($etapes);
                $this->verifierCroissancePourRangEtBornes($etapes);

                $ancienneActive = BaremeEntree::query()
                    ->where('filiale_id', $bareme->filiale_id)
                    ->where('statut', 'actif')
                    ->first();

                if ($ancienneActive !== null) {
                    $ancienneActive->statut = 'archive';
                    $ancienneActive->updated_by = $auteur->getKey();
                    $ancienneActive->save();
                }

                $bareme->statut = 'actif';
                $bareme->date_effet = now();
                $bareme->updated_by = $auteur->getKey();
                $bareme->save();

                return $bareme;
            });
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

    /**
     * ADR-L5-03 point (3), FormRequest EcritureBaremeEntree.etapes.minItems
     * — reverifie ici : un bareme a une seule etape n'a pas de progression.
     *
     * @param  Collection<int, EtapeBareme>  $etapes
     */
    private function verifierAuMoinsDeuxEtapes(Collection $etapes): void
    {
        if ($etapes->count() < 2) {
            throw new DonneeInvalideMetier(
                'bareme_incoherent',
                'Un bareme d\'entree doit compter au moins deux etapes (EF-P3.2).'
            );
        }
    }

    /**
     * EF-P3.2 — CROISSANCE PAR RANG : contrainte multi-lignes, hors de
     * portee d'un CHECK. Rang par rang, dans les deux colonnes ; verifie
     * aussi sans_concurrence >= avec_concurrence sur chaque etape.
     *
     * @param  Collection<int, EtapeBareme>  $etapes
     */
    private function verifierCroissancePourRangEtBornes(Collection $etapes): void
    {
        $precedentAvec = null;
        $precedentSans = null;

        foreach ($etapes as $etape) {
            $avec = CalculProbabilite::enDixMilliemes($etape->proba_avec_concurrence);
            $sans = CalculProbabilite::enDixMilliemes($etape->proba_sans_concurrence);

            if ($sans < $avec) {
                throw new DonneeInvalideMetier(
                    'bareme_incoherent',
                    "L'etape de rang {$etape->rang} a une probabilite sans concurrence ({$etape->proba_sans_concurrence}) inferieure a la probabilite avec concurrence ({$etape->proba_avec_concurrence}) — EF-P3.2."
                );
            }

            if ($precedentAvec !== null && $avec < $precedentAvec) {
                throw new DonneeInvalideMetier(
                    'bareme_incoherent',
                    "La probabilite avec concurrence n'est pas croissante au rang {$etape->rang} (EF-P3.2)."
                );
            }

            if ($precedentSans !== null && $sans < $precedentSans) {
                throw new DonneeInvalideMetier(
                    'bareme_incoherent',
                    "La probabilite sans concurrence n'est pas croissante au rang {$etape->rang} (EF-P3.2)."
                );
            }

            $precedentAvec = $avec;
            $precedentSans = $sans;
        }
    }

    private function estViolationVersionActiveUnique(QueryException $exception): bool
    {
        return in_array((string) ($exception->errorInfo[0] ?? $exception->getCode()), ['23505', '23000'], true)
            && str_contains($exception->getMessage(), self::CONTRAINTE_VERSION_ACTIVE_UNIQUE);
    }
}
