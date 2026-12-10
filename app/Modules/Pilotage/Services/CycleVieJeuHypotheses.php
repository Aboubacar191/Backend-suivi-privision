<?php

namespace Modules\Pilotage\Services;

use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Modules\Core\Exceptions\ConflitDonnees;
use Modules\Core\Exceptions\DonneeInvalideMetier;
use Modules\Core\Models\Filiale;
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
 * ARB-L6-02/03, PRODUCTEUR DU CODE 'periode_chevauchante' : controle de
 * RG-P14 sur valider(decision: 'approuve'), qui NOMME les dates du jeu en
 * conflit dans le message. M-02 (audit Pilotage du 2026-12-10) : ce controle
 * s'executait AVANT la transaction, sur un simple SELECT — pas un verrou ;
 * il tourne desormais A L'INTERIEUR, juste apres un verrou pessimiste sur la
 * ligne Filiale qui serialise toute paire de validations concurrentes de la
 * meme filiale. L'interception du SQLSTATE 23P01 (exclusion_violation,
 * PostgreSQL) OU 45000 (SIGNAL du trigger MySQL qui la remplace sur ce
 * SGBD) reste un FILET de defense en profondeur, pour toute course que ce
 * verrou ne couvrirait pas (FIX-L6-08, deplacement a comportement constant).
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
     *
     * Correctif audit-pilocom F-P02 — "deterministe" ne tenait QUE pour un
     * appelant scope a UNE filiale (ex_jeu_hypotheses_periode_active garantit
     * au plus un jeu actif PAR FILIALE a la fois) : le ->first() d'origine
     * devenait un choix ARBITRAIRE (ordre SQL, aucun critere metier) pour un
     * dirigeant_groupe supervisant plusieurs filiales ayant CHACUNE un jeu
     * actif simultanement. Chemin jamais atteint avant le correctif F-P01
     * (404 immediat du middleware de module, routes/api.php) ; reellement
     * executable depuis que ce role atteint /cascade, /suivi-periode et
     * /hypotheses/{id}/observe sans X-Filiale-Id. 409 'jeu_actif_ambigu'
     * (meme classe d'exception que 'aucun_jeu_actif' ci-dessous, par
     * symetrie) plutot qu'un resultat silencieux : le client doit forcer
     * X-Filiale-Id pour lever l'ambiguite, jamais le serveur ne doit choisir
     * a sa place.
     */
    public function jeuActifCouvrant(): JeuHypotheses
    {
        $aujourdHui = Carbon::now()->toDateString();

        $jeux = JeuHypotheses::with(['repartitionCommercial', 'valideur'])
            ->where('statut', 'actif')
            ->where('date_debut', '<=', $aujourdHui)
            ->where('date_fin', '>=', $aujourdHui)
            ->get();

        if ($jeux->isEmpty()) {
            throw new ConflitDonnees(
                'aucun_jeu_actif',
                "Aucun jeu d'hypotheses actif ne couvre la date du jour pour cette filiale."
            );
        }

        if ($jeux->count() > 1) {
            throw new ConflitDonnees(
                'jeu_actif_ambigu',
                "Plusieurs filiales de votre perimetre ont chacune un jeu d'hypotheses actif pour la date du jour : precisez l'en-tete X-Filiale-Id pour lever l'ambiguite."
            );
        }

        return $jeux->first();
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
     * POST /valider est { decision, commentaire? } depuis la resolution
     * d'AMB-L6-02 (decision utilisateur du 25/10/2026) : 'commentaire' est
     * FACULTATIF sur approbation, OBLIGATOIRE sur rejet (impose par
     * Pilotage\Http\Requests\ValiderJeuHypothesesRequest, jamais ici).
     *
     * @param  'approuve'|'rejete'  $decision
     */
    public function valider(JeuHypotheses $jeu, Utilisateur $directeurGeneral, string $decision, ?string $commentaire = null): JeuHypotheses
    {
        $this->exigerStatut($jeu, 'en_validation');

        if ($decision === 'rejete') {
            $jeu->update(['statut' => 'brouillon', 'commentaire' => $commentaire]);

            return $jeu->refresh();
        }

        try {
            return DB::transaction(function () use ($jeu, $directeurGeneral, $commentaire): JeuHypotheses {
                // M-02 (audit Pilotage du 2026-12-10) : un simple SELECT...EXISTS
                // avant la transaction (ancien emplacement de cet appel) n'est pas
                // un verrou — deux validations concurrentes de la MEME filiale
                // passaient toutes deux le controle avant que l'une des deux
                // n'ait ecrit. On verrouille ici la ligne Filiale (qui existe
                // TOUJOURS, contrairement a une ligne JeuHypotheses 'actif' —
                // le cas justement absent quand il n'y a encore aucun jeu actif)
                // pour serialiser toute paire de validations de cette filiale ;
                // le controle de chevauchement qui suit s'execute alors contre
                // un etat garanti stable jusqu'au commit.
                Filiale::query()->whereKey($jeu->filiale_id)->lockForUpdate()->firstOrFail();

                // ARB-L6-02/03 : controle de RG-P14, desormais a l'abri de la
                // course grace au verrou ci-dessus.
                $this->verifierAbsenceDeChevauchement($jeu);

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
                    'commentaire' => $commentaire,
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
            // 23P01 = exclusion_violation (contrainte d'exclusion PostgreSQL,
            // ADR-L6-02) ; 45000 = SIGNAL leve par le trigger MySQL
            // trg_jeu_hypotheses_exclusion_* qui le remplace sur ce SGBD.
            $sqlState = (string) ($exception->errorInfo[0] ?? $exception->getCode());
            if (in_array($sqlState, ['23P01', '45000'], true)
                || str_contains($exception->getMessage(), 'ex_jeu_hypotheses_periode_active')) {
                throw new DonneeInvalideMetier(
                    'periode_chevauchante',
                    "La periode du jeu chevauche celle d'un autre jeu actif de la filiale."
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
                "La periode du jeu chevauche celle du jeu actif #{$conflit->id} ({$conflit->date_debut->toDateString()} au {$conflit->date_fin->toDateString()})."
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
