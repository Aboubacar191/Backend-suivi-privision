<?php

namespace Modules\Pilotage\Services;

use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Modules\Core\Exceptions\ConflitDonnees;
use Modules\Core\Exceptions\DonneeInvalideMetier;
use Modules\Core\Models\Utilisateur;
use Modules\Pilotage\Jobs\CalculerSuiviPeriode;
use Modules\Pilotage\Models\JeuHypotheses;

/**
 * EF-P6.5, RG-P14, ADR-L6-04 — GARDIEN DES QUATRE TRANSITIONS, et le seul.
 * Sa carte de transitions est LUE par tout appelant qui veut savoir si une
 * transition est permise, JAMAIS RECOPIEE (lecon de BUG-L4-11). Ordonne
 * l'archivage du jeu sortant AVANT l'activation du nouveau (ADR-L6-02),
 * dans la meme transaction.
 *
 * QUATRE TRANSITIONS, ET PAS UNE DE PLUS :
 *   brouillon     -> en_validation  (soumettre, responsable_commercial)
 *   en_validation -> actif          (valider/approuve, DIRECTEUR GENERAL SEUL)
 *   en_validation -> brouillon      (valider/rejete)
 *   actif         -> archive        (a l'activation de la revision qui lui succede)
 *
 * Un jeu ACTIF ne redevient JAMAIS brouillon (EF-P6.6) : toute modification
 * apres activation est une REVISION (Pilotage\Services\RevisionJeuHypotheses,
 * mission separee), jamais un retour en arriere de celui-ci.
 *
 * ARB-L6-02/03, PRODUCTEUR DU CODE 'periode_chevauchante' : controle ANTICIPE
 * de RG-P14 sur valider(decision: 'approuve'), qui NOMME les dates du jeu en
 * conflit dans le message. L'interception du SQLSTATE 23P01
 * (exclusion_violation, contrainte ex_jeu_hypotheses_periode_active) reste le
 * FILET, pour la course entre deux activations concurrentes que le controle
 * anticipe ne peut pas voir (FIX-L6-08, deplacement a comportement constant).
 *
 * ARB-L6-10, PRODUCTEUR : jeuActifCouvrant() resout DETERMINISTIQUEMENT le
 * jeu 'actif' couvrant la date du jour, pour le compte de
 * Pilotage\Http\Controllers\Concerns\ResoutJeuHypotheses (FIX-L6-08).
 */
final class CycleVieJeuHypotheses
{
    public function __construct(private readonly EnregistrementCascade $enregistrementCascade) {}

    /**
     * ARB-L6-10 — resolution DETERMINISTE du jeu 'actif' couvrant la date du
     * jour, bornes incluses (memes bornes fermees que
     * ex_jeu_hypotheses_periode_active, ADR-L6-02). Aucun jeu : 409
     * 'aucun_jeu_actif' — on ne suppose pas un objectif (meme geste que
     * 'aucun_bareme_actif' en L5).
     */
    public function jeuActifCouvrant(): JeuHypotheses
    {
        $aujourdHui = Carbon::now()->toDateString();

        $jeu = JeuHypotheses::with(['repartitionCommercial', 'valideur'])
            ->where('statut', 'actif')
            ->where('date_debut', '<=', $aujourdHui)
            ->where('date_fin', '>=', $aujourdHui)
            ->first();

        if ($jeu === null) {
            throw new ConflitDonnees(
                'aucun_jeu_actif',
                "Aucun jeu d'hypotheses actif ne couvre la date du jour pour cette filiale (RG-P14)."
            );
        }

        return $jeu;
    }

    /**
     * EF-P6.5 — brouillon -> en_validation.
     */
    public function soumettre(JeuHypotheses $jeu): JeuHypotheses
    {
        $this->exigerStatut($jeu, 'brouillon');

        $jeu->update(['statut' => 'en_validation']);

        return $jeu->refresh();
    }

    /**
     * EF-P6.5, RG-P14 — en_validation -> actif (decision 'approuve') ou
     * en_validation -> brouillon (decision 'rejete'). Le corps de
     * POST /valider est { decision }, sans commentaire de refus (AMB-L6-05).
     *
     * @param  'approuve'|'rejete'  $decision
     */
    public function valider(JeuHypotheses $jeu, Utilisateur $directeurGeneral, string $decision): JeuHypotheses
    {
        $this->exigerStatut($jeu, 'en_validation');

        if ($decision === 'rejete') {
            $jeu->update(['statut' => 'brouillon']);

            return $jeu->refresh();
        }

        // ARB-L6-02/03 : controle ANTICIPE de RG-P14, AVANT toute ecriture.
        $this->verifierAbsenceDeChevauchement($jeu);

        try {
            return DB::transaction(function () use ($jeu, $directeurGeneral): JeuHypotheses {
                // ADR-L6-02 : l'archivage du jeu sortant PRECEDE l'activation du
                // nouveau, dans la MEME transaction — sans quoi la contrainte
                // d'exclusion RG-P14 refuserait le chevauchement des deux
                // periodes actives identiques.
                $this->archiverLeJeuReviseSiActif($jeu);

                // ET-P04, ADR-L6-05 : la cascade est recalculee UNE DERNIERE FOIS
                // ICI, PENDANT que le jeu est encore 'en_validation' — le trigger
                // trg_cascade_calculee_gel la figerait des que le statut passe a
                // 'actif'.
                $this->enregistrementCascade->enregistrer($jeu);

                $jeu->update([
                    'statut' => 'actif',
                    'valide_par' => $directeurGeneral->getKey(),
                    'valide_at' => Carbon::now(),
                ]);

                // ADR-L6-07, SECOND DECLENCHEUR : le job est dispatche APRES le
                // commit de CETTE transaction — sans quoi un jeu active a
                // quinze heures resterait vide jusqu'au lendemain. Mettre ce
                // traitement en file ne publie aucun evenement de domaine (seuil
                // emissions_d_evenement_depuis_pilotage non concerne).
                DB::afterCommit(fn () => CalculerSuiviPeriode::dispatch($jeu->filiale_id, $jeu->getKey()));

                return $jeu->refresh();
            });
        } catch (QueryException $exception) {
            if (($exception->errorInfo[0] ?? null) === '23P01') {
                throw new DonneeInvalideMetier(
                    'periode_chevauchante',
                    "La periode du jeu chevauche celle d'un autre jeu actif de la filiale (RG-P14)."
                );
            }

            throw $exception;
        }
    }

    /**
     * ARB-L6-02/03 — controle ANTICIPE de RG-P14, qui NOMME les dates du jeu
     * en conflit dans le message. Exclut le jeu revise (revision_de_id) : il
     * sera archive AVANT l'activation, dans la meme transaction, et ne compte
     * donc pas comme un conflit persistant.
     */
    private function verifierAbsenceDeChevauchement(JeuHypotheses $jeu): void
    {
        $conflit = JeuHypotheses::query()
            ->where('filiale_id', $jeu->filiale_id)
            ->where('statut', 'actif')
            ->where('id', '!=', $jeu->getKey())
            ->when($jeu->revision_de_id !== null, fn ($requete) => $requete->where('id', '!=', $jeu->revision_de_id))
            ->where('date_debut', '<=', $jeu->date_fin)
            ->where('date_fin', '>=', $jeu->date_debut)
            ->first();

        if ($conflit !== null) {
            throw new DonneeInvalideMetier(
                'periode_chevauchante',
                "La periode du jeu chevauche celle du jeu actif #{$conflit->id} ({$conflit->date_debut->toDateString()} au {$conflit->date_fin->toDateString()}) (RG-P14)."
            );
        }
    }

    private function archiverLeJeuReviseSiActif(JeuHypotheses $jeu): void
    {
        if ($jeu->revision_de_id === null) {
            return;
        }

        $jeuRevise = $jeu->revisionDe;

        if ($jeuRevise !== null && $jeuRevise->statut === 'actif') {
            $jeuRevise->update(['statut' => 'archive']);
        }
    }

    private function exigerStatut(JeuHypotheses $jeu, string $statutRequis): void
    {
        if ($jeu->statut !== $statutRequis) {
            throw new ConflitDonnees(
                'transition_interdite',
                "Transition refusee : le jeu d'hypotheses {$jeu->id} est en statut '{$jeu->statut}', '{$statutRequis}' attendu."
            );
        }
    }
}
