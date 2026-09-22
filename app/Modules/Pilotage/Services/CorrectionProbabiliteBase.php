<?php

namespace Modules\Pilotage\Services;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Modules\Core\Exceptions\ConflitDonnees;
use Modules\Core\Models\Utilisateur;
use Modules\Pilotage\Models\EntreePipeline;

/**
 * EF-P3.6 — UNIQUE chemin autorise a modifier entree_pipeline.probabilite_base.
 * Le trigger trg_entree_pipeline_gel (ADR-L5-02) n'admet cette ecriture QUE
 * si corrige_par ET motif_correction sont renseignes par le MEME UPDATE :
 * ce service les ecrit systematiquement ensemble, jamais l'un sans l'autre.
 *
 * Ajoute une ligne d'historique 'correction_base' (ADR-L5-05).
 */
final class CorrectionProbabiliteBase
{
    private const CONTRAINTE_GEL = 'pilotage_entree_figee';

    public function __construct(private readonly HistoriqueProbabilite $historique) {}

    /**
     * Toute violation du trigger de gel (une colonne gelee sans exception
     * aurait ete touchee par un appelant defaillant) est traduite en 409
     * 'entree_figee', JAMAIS un 500 — meme patron que la collision
     * d'EntreeAuPipeline::ouvrir(). Les bornes de $probabiliteBase
     * ([0,0001 ; 1,0000], <= plafond) sont verifiees en amont par la
     * FormRequest (422 DE FORME, SANS code — ARCHI-L5
     * conventions.gestion_erreurs) et retenues EN BASE par le CHECK
     * chk_entree_pipeline_probas : ce service ne duplique pas ce controle.
     */
    public function corriger(EntreePipeline $entree, Utilisateur $responsable, string $probabiliteBase, string $motif): EntreePipeline
    {
        try {
            return DB::transaction(function () use ($entree, $responsable, $probabiliteBase, $motif): EntreePipeline {
                $entree->probabilite_base = $probabiliteBase;
                $entree->corrige_par = $responsable->getKey();
                $entree->motif_correction = $motif;
                $entree->updated_by = $responsable->getKey();
                $entree->save();

                $this->historique->enregistrer(
                    filialeId: $entree->filiale_id,
                    pisteId: $entree->piste_id,
                    date: now()->toDateString(),
                    probabilite: $probabiliteBase,
                    score: null,
                    valeurPiste: $entree->montant_estime,
                    caPondere: HistoriqueProbabilite::caPondere($entree->montant_estime, $probabiliteBase),
                    declencheur: 'correction_base',
                    auteurId: $responsable->getKey(),
                );

                return $entree;
            });
        } catch (QueryException $exception) {
            if ($this->estViolationDuGel($exception)) {
                throw new ConflitDonnees(
                    'entree_figee',
                    "La correction de probabilite_base a ete refusee par le gel de l'entree (RG-P04, EF-P3.6)."
                );
            }

            throw $exception;
        }
    }

    private function estViolationDuGel(QueryException $exception): bool
    {
        return str_contains($exception->getMessage(), self::CONTRAINTE_GEL);
    }
}
