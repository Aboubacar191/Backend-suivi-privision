<?php

namespace Modules\Pilotage\Services;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Modules\Core\Exceptions\ConflitDonnees;
use Modules\Pilotage\Models\CascadeCalculee;
use Modules\Pilotage\Models\JeuHypotheses;

/**
 * ADR-L6-04, seuils_qualite.ecrivains_de_cascade_calculee = 1 — SEUL
 * ECRIVAIN de pilotage_cascade_calculee, de tout le projet. Remplace les
 * lignes du jeu dans UNE transaction. CalculCascade N'ECRIT RIEN : c'est ce
 * qui rend POST /pilotage/cascade/simuler (EF-P7.9) sans risque de
 * persistance accidentelle.
 *
 * SEUL FICHIER, avec Pilotage\Services\AgregatJeuHypotheses, autorise a
 * supprimer des lignes de pilotage_cascade_calculee (seuils_qualite.
 * fichiers_de_pilotage_autorises_a_supprimer = 2) — et seulement lorsque le
 * jeu parent n'est pas 'actif' ni 'archive', ce que le trigger
 * trg_cascade_calculee_gel (famille 3, ADR-L6-05) verifie EN BASE
 * independamment de ce service. La cascade d'un jeu active est FIGEE AVEC
 * LUI (ET-P04) : elle se recalcule une derniere fois DANS la transaction
 * d'activation, avant que le statut ne passe a 'actif'
 * (Pilotage\Services\CycleVieJeuHypotheses, mission separee).
 *
 * TROIS APPELANTS, ET TROIS SEULEMENT (ARB-L6-06 amende le 25/10/2026,
 * ECART-L6-01 ferme) : AgregatJeuHypotheses::creer(),
 * AgregatJeuHypotheses::modifier(), CycleVieJeuHypotheses::valider() sur
 * approbation. Les deux premiers operent sur un jeu encore en 'brouillon'
 * (cascade RECALCULABLE, jamais figee) ; le troisieme la FIGE.
 */
final class EnregistrementCascade
{
    public function __construct(private readonly CalculCascade $calculCascade) {}

    /**
     * @return array{
     *     lignes: list<array{ligne_offre_id: int, objectif_ligne: int, affaires: int, offres: int, pipeline_requis: int, rdv_requis: int, pistes_requises: int}>,
     *     total: array{objectif_ligne: int, affaires: int, offres: int, pipeline_requis: int, rdv_requis: int, pistes_requises: int},
     *     ecart: array{fcfa: int, ratio: string}
     * }
     */
    public function enregistrer(JeuHypotheses $jeu): array
    {
        if (in_array($jeu->statut, ['actif', 'archive'], true)) {
            throw new ConflitDonnees(
                'cascade_figee',
                "La cascade du jeu d'hypotheses {$jeu->id} est figee (statut '{$jeu->statut}', ET-P04, ADR-L6-05)."
            );
        }

        $lignesHypotheses = $jeu->lignes()->get(['ligne_offre_id', 'part', 'ticket_moyen']);

        $resultat = $this->calculCascade->calculer(
            objectifCa: $jeu->objectif_ca,
            tauxClosingDecimal: $jeu->taux_closing,
            tauxPisteOffreDecimal: $jeu->taux_piste_offre,
            rdvMoyensParOffreDecimal: $jeu->rdv_moyens_par_offre,
            lignes: $lignesHypotheses->map(static fn ($ligne): array => [
                'ligne_offre_id' => $ligne->ligne_offre_id,
                'part' => $ligne->part,
                'ticket_moyen' => $ligne->ticket_moyen,
            ])->all(),
        );

        $maintenant = Carbon::now();

        DB::transaction(function () use ($jeu, $resultat, $maintenant): void {
            CascadeCalculee::query()->where('jeu_id', $jeu->getKey())->delete();

            foreach ($resultat['lignes'] as $ligne) {
                $this->creerLigneCascade($jeu, $ligne['ligne_offre_id'], $ligne, $maintenant);
            }

            $this->creerLigneCascade($jeu, null, $resultat['total'], $maintenant);
        });

        return $resultat;
    }

    /**
     * @param  array{objectif_ligne: int, affaires: int, offres: int, pipeline_requis: int, rdv_requis: int, pistes_requises: int}  $valeurs
     */
    private function creerLigneCascade(JeuHypotheses $jeu, ?int $ligneOffreId, array $valeurs, Carbon $calculeAt): void
    {
        CascadeCalculee::query()->create([
            'filiale_id' => $jeu->filiale_id,
            'jeu_id' => $jeu->getKey(),
            'ligne_offre_id' => $ligneOffreId,
            'objectif_ligne' => $valeurs['objectif_ligne'],
            'affaires' => $valeurs['affaires'],
            'offres' => $valeurs['offres'],
            'pipeline_requis' => $valeurs['pipeline_requis'],
            'rdv_requis' => $valeurs['rdv_requis'],
            'pistes_requises' => $valeurs['pistes_requises'],
            'calcule_at' => $calculeAt,
        ]);
    }
}
