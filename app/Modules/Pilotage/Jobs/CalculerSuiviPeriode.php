<?php

namespace Modules\Pilotage\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Modules\Core\Contracts\EmetteurNotification;
use Modules\Core\Services\ActivationModule;
use Modules\Core\Services\DemandeNotification;
use Modules\Core\Services\ResolutionDestinataires;
use Modules\Pilotage\Models\JeuHypotheses;
use Modules\Pilotage\Services\SuiviDePeriode;

/**
 * ADR-L6-07 — job d'un couple (filiale, jeu actif), dispatche par la commande
 * pilotage:calculer-suivi-periode (quotidienne) et par
 * Pilotage\Services\CycleVieJeuHypotheses APRES le commit de la transaction
 * d'activation d'un jeu (mission separee). FORME IDENTIQUE aux ecouteurs de
 * L5 : ShouldQueue, queue 'default', tries = 5, backoff [10, 60, 300, 900].
 *
 * C'EST LE PREMIER CODE DU PROJET SANS UTILISATEUR AUTHENTIFIE : le Global
 * Scope FiltragePerimetreFiliale ne filtre PAS ici (comportement voulu et
 * documente). CE JOB NE DESACTIVE DONC RIEN (aucun withoutGlobalScope) : il
 * porte lui-meme un where('filiale_id', ...) EXPLICITE sur CHAQUE requete
 * qui touche une donnee commerciale — c'est le meme mecanisme qui est a la
 * racine de BUG-L4-14, transpose a la console.
 *
 * METTRE UN TRAITEMENT EN FILE N'EST PAS PUBLIER UN EVENEMENT DE DOMAINE : le
 * seuil emissions_d_evenement_depuis_pilotage = 0 n'est pas concerne
 * (ADR-L6-07) — aucun appel direct au systeme d'evenements n'est fait ici.
 * pilotage N'EMET AUCUNE NOTIFICATION EN NOM PROPRE (ADR-L6-06) : ce job
 * calcule et JOURNALISE chaque transition de statut dans le canal
 * applicatif 'pilotage' — cette ligne de journal est le POINT D'ACCROCHE DE
 * L7, nommee comme telle, a NE PAS SUPPRIMER NI RENOMMER.
 *
 * ARCHI-L7 § ADR-L7-01, ADR-L7-02, notifications.ce_qui_la_remplit point
 * (C) (L7b) — EF-P7.7 EST BRANCHEE SUR CE MEME POINT D'ACCROCHE, AUCUN
 * SECOND MECANISME DE DETECTION : quand une transition FAIT ENTRER le mois
 * en statut 'vigilance' (ancien_statut different de 'vigilance', nouveau
 * 'vigilance' -- y compris depuis une premiere evaluation, ancien_statut
 * null), une notification 'statut_periode_degrade' part vers « le
 * responsable commercial et le directeur general » (Core\Services\
 * ResolutionDestinataires), a travers Core\Contracts\EmetteurNotification
 * (jamais Core\Models\Notification ni core_notification : pilotage ne NOMME
 * aucune table de core, seuils_qualite.
 * ecritures_de_pilotage_dans_une_table_core = 0). objet_type/objet_id
 * restent NULS ICI (jamais l'un sans l'autre, CHECK de table) : SuiviPeriode
 * est cle par (jeu_id, mois), pas par un identifiant unitaire que ce job
 * porte -- forcer un id romprait le contrat gele de Pilotage\Services\
 * SuiviDePeriode::calculer() pour un besoin hors de son perimetre.
 */
final class CalculerSuiviPeriode implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use SerializesModels;

    public string $queue = 'default';

    public int $tries = 5;

    /** @var array<int, int> */
    public array $backoff = [10, 60, 300, 900];

    public function __construct(
        public readonly int $filialeId,
        public readonly int $jeuId,
    ) {}

    public function handle(
        ActivationModule $activationModule,
        SuiviDePeriode $suiviDePeriode,
        EmetteurNotification $emetteurNotification,
        ResolutionDestinataires $resolutionDestinataires,
    ): void {
        if (! $activationModule->estActif($this->filialeId, 'pilotage')) {
            return;
        }

        // where('filiale_id', ...) EXPLICITE : sans utilisateur authentifie,
        // le Global Scope ne filtre pas — c'est CETTE ligne, et elle seule,
        // qui cloisonne le chemin console (ADR-L6-07, BUG-L4-14).
        $jeu = JeuHypotheses::query()
            ->where('filiale_id', $this->filialeId)
            ->where('id', $this->jeuId)
            ->where('statut', 'actif')
            ->first();

        if ($jeu === null) {
            return;
        }

        $debut = microtime(true);
        $transitions = $suiviDePeriode->calculer($jeu);
        $dureeMs = (int) ((microtime(true) - $debut) * 1000);

        foreach ($transitions as $transition) {
            // POINT D'ACCROCHE DE L7 (ADR-L6-06) : cette ligne journalise la
            // transition de statut d'un mois -- NE PAS SUPPRIMER NI
            // RENOMMER.
            Log::info('pilotage.suivi_periode.transition', [
                'filiale_id' => $this->filialeId,
                'jeu_id' => $this->jeuId,
                'mois' => $transition['mois'],
                'ancien_statut' => $transition['ancien_statut'],
                'nouveau_statut' => $transition['nouveau_statut'],
            ]);

            // EF-P7.7 (L7b) -- « passage en Vigilance » : le mois ENTRE en
            // 'vigilance' (ancien different de 'vigilance', y compris NULL
            // pour une premiere evaluation), jamais une transition qui EN
            // SORT ou qui reste a 'vigilance'.
            if ($transition['nouveau_statut'] === 'vigilance' && $transition['ancien_statut'] !== 'vigilance') {
                $destinataires = array_values(array_unique(array_merge(
                    $resolutionDestinataires->responsablesCommerciauxDeFiliale($this->filialeId),
                    $resolutionDestinataires->directeurGeneralDeFiliale($this->filialeId),
                )));

                $emetteurNotification->emettre(new DemandeNotification(
                    type: 'statut_periode_degrade',
                    filialeId: $this->filialeId,
                    destinataires: $destinataires,
                    titre: 'Suivi de periode en vigilance',
                    message: "Le mois {$transition['mois']} du suivi de periode (jeu #{$this->jeuId}) est passe en statut vigilance.",
                ));
            }
        }

        // ET-P11 — journalisation des recalculs de masse : volume traite et duree.
        Log::info('pilotage.suivi_periode.calcule', [
            'filiale_id' => $this->filialeId,
            'jeu_id' => $this->jeuId,
            'mois_traites' => count($transitions),
            'duree_ms' => $dureeMs,
        ]);
    }
}
