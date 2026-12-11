<?php

namespace Modules\Pilotage\Services;

use Illuminate\Support\Carbon;
use Modules\Core\Exceptions\ConflitDonnees;
use Modules\Pilotage\Models\JeuHypotheses;

/**
 * EF-P6.6 (« verrouiller un jeu active : toute modification cree une
 * revision tracee, la prevision anterieure restant consultable ») et EF-P6.7
 * (duplication d'une periode sur la suivante) — ADR-L6-04. UNE SEULE
 * implementation pour les deux besoins : copie integrale de l'agregat dans
 * un NOUVEAU jeu en 'brouillon'.
 *
 *   reviser()                       : revision_de_id = jeu source, MEMES dates
 *   dupliquerSurLaPeriodeSuivante() : revision_de_id = null, dates DECALEES
 *
 * DELEGUE A Pilotage\Services\AgregatJeuHypotheses ET NE FAIT AUCUN INSERT
 * PROPRE (seuils_qualite.ecrivains_du_jeu_d_hypotheses) : les CONTROLES DE
 * SOMME ET DE COMPLETUDE s'appliquent donc a la copie exactement comme a
 * toute autre ecriture.
 *
 * L'ANCIEN JEU N'EST JAMAIS MODIFIE ICI : il reste 'actif' (ou tout autre
 * statut) et pleinement consultable avec sa cascade (EF-P6.6) — seul
 * Pilotage\Services\CycleVieJeuHypotheses l'archive, et seulement a
 * l'activation de la revision qui lui succede (ADR-L6-02).
 */
final class RevisionJeuHypotheses
{
    public function __construct(private readonly AgregatJeuHypotheses $agregat) {}

    /**
     * EF-P6.6 — copie sur la MEME periode, revision_de_id renseigne.
     *
     * GARDE AJOUTEE le 26/10/2026 (ECART-L6-02 ferme, decision utilisateur) :
     * seul un jeu 'actif' se revise — EF-P6.6 parle exactement de
     * « verrouiller un jeu ACTIF ». Un 'brouillon' se modifie directement
     * (PATCH /pilotage/hypotheses/{id}, ECART-L6-01) ; un jeu 'en_validation'
     * n'a pas encore ete tranche par le directeur general ; un jeu 'archive'
     * a deja ete remplace par la revision qui lui succede — le reviser a
     * nouveau creerait une branche orpheline, jamais reliee a la chaine
     * revision_de_id consommee par hypotheses-revisions.ts.
     */
    public function reviser(JeuHypotheses $jeuSource, ?string $libelle = null): JeuHypotheses
    {
        if ($jeuSource->statut !== 'actif') {
            throw new ConflitDonnees(
                'jeu_non_actif',
                "Le jeu d'hypotheses {$jeuSource->id} n'est pas actif (statut '{$jeuSource->statut}') : seul un jeu actif peut etre revise (EF-P6.6)."
            );
        }

        return $this->copier(
            $jeuSource,
            revisionDeId: $jeuSource->getKey(),
            dateDebut: $jeuSource->date_debut,
            dateFin: $jeuSource->date_fin,
            libelle: $libelle,
        );
    }

    /**
     * EF-P6.7 — copie sur une periode DECALEE, revision_de_id nul : ce n'est
     * pas une revision d'un jeu existant, c'est une nouvelle periode
     * preparee a l'avance a partir des memes hypotheses.
     */
    public function dupliquerSurLaPeriodeSuivante(JeuHypotheses $jeuSource, Carbon $dateDebut, Carbon $dateFin, ?string $libelle = null): JeuHypotheses
    {
        return $this->copier(
            $jeuSource,
            revisionDeId: null,
            dateDebut: $dateDebut,
            dateFin: $dateFin,
            libelle: $libelle,
        );
    }

    private function copier(JeuHypotheses $jeuSource, ?int $revisionDeId, Carbon $dateDebut, Carbon $dateFin, ?string $libelle): JeuHypotheses
    {
        $entete = [
            'filiale_id' => $jeuSource->filiale_id,
            'libelle' => $libelle ?? $jeuSource->libelle,
            'date_debut' => $dateDebut->toDateString(),
            'date_fin' => $dateFin->toDateString(),
            'objectif_ca' => $jeuSource->objectif_ca,
            'taux_closing' => $jeuSource->taux_closing,
            'taux_piste_offre' => $jeuSource->taux_piste_offre,
            'rdv_moyens_par_offre' => $jeuSource->rdv_moyens_par_offre,
            'scenario' => $jeuSource->scenario,
            'revision_de_id' => $revisionDeId,
        ];

        $lignes = $jeuSource->lignes()
            ->get(['ligne_offre_id', 'part', 'ticket_moyen'])
            ->map(static fn ($ligne): array => [
                'ligne_offre_id' => $ligne->ligne_offre_id,
                'part' => $ligne->part,
                'ticket_moyen' => $ligne->ticket_moyen,
            ])->all();

        $repartitionMensuelle = $this->copierRepartitionMensuelle($jeuSource, $dateDebut, $dateFin);

        $repartitionCommercial = $jeuSource->repartitionCommercial()
            ->get(['utilisateur_id', 'part'])
            ->map(static fn ($ligne): array => [
                'utilisateur_id' => $ligne->utilisateur_id,
                'part' => $ligne->part,
            ])->all();

        return $this->agregat->creer($entete, $lignes, $repartitionMensuelle, $repartitionCommercial);
    }

    /**
     * Les POIDS MENSUELS sont conserves DANS L'ORDRE (mois croissant) et
     * reportes sur les mois calendaires de la NOUVELLE periode — meme
     * nombre de mois attendu, sans quoi Pilotage\Services\AgregatJeuHypotheses
     * refusera 'mois_manquants'.
     *
     * @return list<array{mois: string, poids: string}>
     */
    private function copierRepartitionMensuelle(JeuHypotheses $jeuSource, Carbon $dateDebut, Carbon $dateFin): array
    {
        $poidsOrdonnes = $jeuSource->repartitionMensuelle()->orderBy('mois')->pluck('poids')->all();
        $nouveauxMois = $this->moisCalendairesDeLaPeriode($dateDebut, $dateFin);

        $repartition = [];

        foreach ($poidsOrdonnes as $index => $poids) {
            $repartition[] = ['mois' => $nouveauxMois[$index] ?? $nouveauxMois[array_key_last($nouveauxMois)], 'poids' => $poids];
        }

        return $repartition;
    }

    /**
     * @return list<string>
     */
    private function moisCalendairesDeLaPeriode(Carbon $dateDebut, Carbon $dateFin): array
    {
        $mois = [];
        $curseur = $dateDebut->copy()->startOfMonth();
        $dernierMois = $dateFin->copy()->startOfMonth();

        while ($curseur->lessThanOrEqualTo($dernierMois)) {
            $mois[] = $curseur->toDateString();
            $curseur->addMonth();
        }

        return $mois;
    }
}
