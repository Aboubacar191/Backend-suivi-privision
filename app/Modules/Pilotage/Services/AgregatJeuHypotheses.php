<?php

namespace Modules\Pilotage\Services;

use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Modules\Core\Exceptions\ConflitDonnees;
use Modules\Core\Exceptions\DonneeInvalideMetier;
use Modules\Core\Models\Utilisateur;
use Modules\Pilotage\Models\HypotheseLigne;
use Modules\Pilotage\Models\JeuHypotheses;
use Modules\Pilotage\Models\LigneOffre;
use Modules\Pilotage\Models\RepartitionCommercial;
use Modules\Pilotage\Models\RepartitionMensuelle;

/**
 * EF-P6.1 a EF-P6.4, ADR-L6-04 — SEUL POINT D'ECRITURE de
 * pilotage_jeu_hypotheses, hypothese_ligne, repartition_mensuelle et
 * repartition_commercial. Un jeu d'hypotheses est un AGREGAT : l'en-tete et
 * ses trois tables filles s'ecrivent D'UN SEUL BLOC, DANS UNE TRANSACTION.
 * TROIS CONTROLES DE SOMME (en DIX-MILLIEMES ENTIERS, jamais en flottants)
 * et QUATRE CONTROLES DE COMPLETUDE A CHAQUE ECRITURE — pas seulement a
 * l'activation (reponse a BUG-L5-01).
 *
 * SEUL FICHIER, avec Pilotage\Services\EnregistrementCascade, autorise a
 * supprimer des lignes dans app/Modules/Pilotage/ (seuils_qualite.
 * fichiers_de_pilotage_autorises_a_supprimer = 2) — et seulement lorsque le
 * jeu parent est en 'brouillon', ce que le trigger trg_*_gel de la famille 2
 * (ADR-L6-05) verifie EN BASE independamment de ce service.
 *
 * ARB-L6-06, PRODUCTEUR : TOUT jeu possede une cascade des sa creation —
 * creer() appelle EnregistrementCascade::enregistrer() DANS LA MEME
 * transaction, ce qui rend l'invariant vrai quel que soit l'appelant (HTTP,
 * commande, job, import), et non plus seulement depuis le controleur
 * (FIX-L6-08, deplacement a comportement constant). AMENDE le 25/10/2026
 * (ECART-L6-01 ferme, decision utilisateur) : modifier() l'appelle AUSSI,
 * pour la meme raison — un brouillon modifie ne doit jamais laisser lire
 * une cascade perimee. TROIS moments de recalcul en tout, et trois
 * seulement : creer(), modifier(), et CycleVieJeuHypotheses::valider() sur
 * approbation (seul moment qui FIGE, les deux premiers portant tous deux
 * sur un jeu encore en 'brouillon').
 *
 * ARB-L6-04, PRODUCTEUR DU CODE 'periode_trop_longue' : controle ANTICIPE de
 * la duree maximale de 24 mois, AVANT toute ecriture — DOUBLE en base par le
 * CHECK chk_jeu_hypotheses_duree_max, dont le SQLSTATE 23514 reste
 * intercepte ICI comme FILET, jamais laisse remonter en 500 (FIX-L6-08).
 */
final class AgregatJeuHypotheses
{
    public function __construct(private readonly EnregistrementCascade $enregistrementCascade) {}

    /**
     * @param  array<string, mixed>  $entete
     * @param  list<array{ligne_offre_id: int, part: string, ticket_moyen: int}>  $lignes
     * @param  list<array{mois: string, poids: string}>  $repartitionMensuelle
     * @param  list<array{utilisateur_id: int, part: string}>  $repartitionCommercial
     */
    public function creer(array $entete, array $lignes, array $repartitionMensuelle, array $repartitionCommercial): JeuHypotheses
    {
        $this->verifierDureeMaximale((string) $entete['date_debut'], (string) $entete['date_fin']);

        try {
            return DB::transaction(function () use ($entete, $lignes, $repartitionMensuelle, $repartitionCommercial): JeuHypotheses {
                $jeu = JeuHypotheses::query()->create($entete);

                $this->remplacerLignesFilles($jeu, $lignes, $repartitionMensuelle, $repartitionCommercial);

                // ARB-L6-06 : TOUT jeu possede une cascade des sa creation,
                // ecrite DANS LA MEME transaction que l'agregat.
                $this->enregistrementCascade->enregistrer($jeu);

                return $jeu->fresh(['lignes', 'repartitionMensuelle', 'repartitionCommercial']);
            });
        } catch (QueryException $exception) {
            if (in_array((string) ($exception->errorInfo[0] ?? $exception->getCode()), ['23514', 'HY000'], true)
                && str_contains($exception->getMessage(), 'chk_jeu_hypotheses_duree_max')) {
                throw new DonneeInvalideMetier('periode_trop_longue', 'La periode depasse la duree maximale de 24 mois (ADR-L6-04).');
            }

            throw $exception;
        }
    }

    /**
     * ARB-L6-04 — controle ANTICIPE : date_fin >= date_debut + 24 mois,
     * verifie AVANT l'ecriture. Doublee en base par CHECK
     * chk_jeu_hypotheses_duree_max (filet, jamais atteint si ce controle est
     * correct — intercepte dans creer()).
     */
    private function verifierDureeMaximale(string $dateDebut, string $dateFin): void
    {
        $debut = Carbon::parse($dateDebut);
        $fin = Carbon::parse($dateFin);

        if ($fin->greaterThanOrEqualTo($debut->copy()->addMonths(24))) {
            throw new DonneeInvalideMetier(
                'periode_trop_longue',
                "La periode du {$dateDebut} au {$dateFin} depasse la duree maximale de 24 mois (ADR-L6-04)."
            );
        }
    }

    /**
     * ADR-L6-04 — un jeu ACTIF ne redevient JAMAIS brouillon : seul un jeu
     * en 'brouillon' peut etre modifie ici. Le trigger trg_jeu_hypotheses_gel
     * (famille 1, ADR-L6-05) est le FILET ; ce controle applicatif est
     * l'INTERFACE, qui rend un message lisible.
     *
     * CONTROLE DE DUREE MAXIMALE AJOUTE le 25/10/2026 (ECART-L6-01 ferme) :
     * un PATCH peut changer date_debut/date_fin au meme titre qu'un POST, et
     * doit donc subir le MEME controle ANTICIPE qu'elles (ARB-L6-04) — sans
     * quoi seul le CHECK chk_jeu_hypotheses_duree_max en base l'aurait
     * intercepte, en 500 brut plutot qu'en 422 'periode_trop_longue' lisible.
     *
     * @param  array<string, mixed>  $entete
     * @param  list<array{ligne_offre_id: int, part: string, ticket_moyen: int}>  $lignes
     * @param  list<array{mois: string, poids: string}>  $repartitionMensuelle
     * @param  list<array{utilisateur_id: int, part: string}>  $repartitionCommercial
     */
    public function modifier(JeuHypotheses $jeu, array $entete, array $lignes, array $repartitionMensuelle, array $repartitionCommercial): JeuHypotheses
    {
        if ($jeu->statut !== 'brouillon') {
            throw new ConflitDonnees(
                'jeu_fige',
                "Le jeu d'hypotheses {$jeu->id} n'est plus modifiable (statut '{$jeu->statut}', EF-P6.6)."
            );
        }

        $this->verifierDureeMaximale((string) $entete['date_debut'], (string) $entete['date_fin']);

        try {
            return $this->ecrireModification($jeu, $entete, $lignes, $repartitionMensuelle, $repartitionCommercial);
        } catch (QueryException $exception) {
            if (in_array((string) ($exception->errorInfo[0] ?? $exception->getCode()), ['23514', 'HY000'], true)
                && str_contains($exception->getMessage(), 'chk_jeu_hypotheses_duree_max')) {
                throw new DonneeInvalideMetier('periode_trop_longue', 'La periode depasse la duree maximale de 24 mois (ADR-L6-04).');
            }

            throw $exception;
        }
    }

    /**
     * @param  array<string, mixed>  $entete
     * @param  list<array{ligne_offre_id: int, part: string, ticket_moyen: int}>  $lignes
     * @param  list<array{mois: string, poids: string}>  $repartitionMensuelle
     * @param  list<array{utilisateur_id: int, part: string}>  $repartitionCommercial
     */
    private function ecrireModification(JeuHypotheses $jeu, array $entete, array $lignes, array $repartitionMensuelle, array $repartitionCommercial): JeuHypotheses
    {
        return DB::transaction(function () use ($jeu, $entete, $lignes, $repartitionMensuelle, $repartitionCommercial): JeuHypotheses {
            $jeu->update($entete);

            $this->remplacerLignesFilles($jeu, $lignes, $repartitionMensuelle, $repartitionCommercial);

            // ARB-L6-06 AMENDE le 25/10/2026 (ECART-L6-01 ferme, decision
            // utilisateur) : TROISIEME moment de recalcul, pas un de plus
            // que necessaire. Sans lui, la cascade d'un brouillon modifie
            // (nouveau ticket_moyen, nouvelle part) resterait celle de sa
            // derniere ecriture jusqu'a l'activation — un ecart silencieux
            // entre ce que le responsable vient de changer et ce que
            // GET /pilotage/cascade lui montre. Symetrique de creer() :
            // les DEUX sont des ecritures completes de l'agregat en
            // 'brouillon', le troisieme moment (valider/approuve) restant
            // le seul a figer la cascade d'un jeu qui ne bougera plus.
            $this->enregistrementCascade->enregistrer($jeu);

            return $jeu->fresh(['lignes', 'repartitionMensuelle', 'repartitionCommercial']);
        });
    }

    /**
     * @param  list<array{ligne_offre_id: int, part: string, ticket_moyen: int}>  $lignes
     * @param  list<array{mois: string, poids: string}>  $repartitionMensuelle
     * @param  list<array{utilisateur_id: int, part: string}>  $repartitionCommercial
     */
    private function remplacerLignesFilles(JeuHypotheses $jeu, array $lignes, array $repartitionMensuelle, array $repartitionCommercial): void
    {
        // QUATRE CONTROLES DE COMPLETUDE, avant toute ecriture.
        $this->validerLignesOffreActives($jeu, $lignes);
        $this->validerCouvertureMensuelle($jeu, $repartitionMensuelle);
        $this->validerCommerciauxDeLaFiliale($jeu, $repartitionCommercial);

        // TROIS CONTROLES DE SOMME, en DIX-MILLIEMES ENTIERS.
        $this->validerSommeDixMilliemes($lignes, 'part', 'somme_parts_lignes_invalide', 'des parts des lignes');
        $this->validerSommeDixMilliemes($repartitionMensuelle, 'poids', 'somme_poids_mensuels_invalide', 'des poids mensuels');

        if ($repartitionCommercial !== []) {
            $this->validerSommeDixMilliemes($repartitionCommercial, 'part', 'somme_parts_commerciaux_invalide', 'des parts des commerciaux');
        }

        // REMPLACEMENT INTEGRAL — derogation NOMMEE et BORNEE a ce service,
        // au statut 'brouillon' (garanti ci-dessus et par le trigger),
        // ADR-L6-04.
        HypotheseLigne::query()->where('jeu_id', $jeu->getKey())->delete();
        RepartitionMensuelle::query()->where('jeu_id', $jeu->getKey())->delete();
        RepartitionCommercial::query()->where('jeu_id', $jeu->getKey())->delete();

        foreach ($lignes as $ligne) {
            HypotheseLigne::query()->create([
                'filiale_id' => $jeu->filiale_id,
                'jeu_id' => $jeu->getKey(),
                'ligne_offre_id' => $ligne['ligne_offre_id'],
                'part' => $ligne['part'],
                'ticket_moyen' => $ligne['ticket_moyen'],
            ]);
        }

        foreach ($repartitionMensuelle as $mois) {
            RepartitionMensuelle::query()->create([
                'filiale_id' => $jeu->filiale_id,
                'jeu_id' => $jeu->getKey(),
                'mois' => $mois['mois'],
                'poids' => $mois['poids'],
            ]);
        }

        foreach ($repartitionCommercial as $commercial) {
            RepartitionCommercial::query()->create([
                'filiale_id' => $jeu->filiale_id,
                'jeu_id' => $jeu->getKey(),
                'utilisateur_id' => $commercial['utilisateur_id'],
                'part' => $commercial['part'],
            ]);
        }
    }

    /**
     * Chaque ligne d'offre visee doit etre ACTIVE et appartenir a la MEME
     * filiale que le jeu (regle d'ecriture non portee par une FK).
     *
     * @param  list<array{ligne_offre_id: int, part: string, ticket_moyen: int}>  $lignes
     */
    private function validerLignesOffreActives(JeuHypotheses $jeu, array $lignes): void
    {
        $ligneOffreIds = array_column($lignes, 'ligne_offre_id');

        $ligneOffres = LigneOffre::query()->whereIn('id', $ligneOffreIds)->get()->keyBy('id');

        foreach ($ligneOffreIds as $ligneOffreId) {
            $ligneOffre = $ligneOffres->get($ligneOffreId);

            $estValide = $ligneOffre !== null
                && $ligneOffre->actif === true
                && $ligneOffre->filiale_id === $jeu->filiale_id;

            if (! $estValide) {
                throw new DonneeInvalideMetier(
                    'ligne_offre_inactive',
                    "La ligne d'offre {$ligneOffreId} n'est pas active ou n'appartient pas a la filiale du jeu."
                );
            }
        }
    }

    /**
     * REGLE D'ECRITURE, testee : la table porte EXACTEMENT un mois par mois
     * calendaire de [date_debut, date_fin], sans trou ni debordement.
     *
     * @param  list<array{mois: string, poids: string}>  $repartitionMensuelle
     */
    private function validerCouvertureMensuelle(JeuHypotheses $jeu, array $repartitionMensuelle): void
    {
        $moisAttendus = $this->moisCalendairesDeLaPeriode($jeu->date_debut, $jeu->date_fin);

        $moisFournis = array_map(
            static fn (array $mois): string => Carbon::parse($mois['mois'])->startOfMonth()->toDateString(),
            $repartitionMensuelle,
        );

        sort($moisAttendus);
        sort($moisFournis);

        if ($moisAttendus !== $moisFournis) {
            throw new DonneeInvalideMetier(
                'mois_manquants',
                'La repartition mensuelle ne couvre pas exactement chaque mois calendaire de la periode '.
                "[{$jeu->date_debut->toDateString()}, {$jeu->date_fin->toDateString()}], sans trou ni debordement."
            );
        }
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

    /**
     * REGLE D'ECRITURE, testee : l'utilisateur vise appartient a la filiale
     * du jeu et porte le role 'commercial' ou 'responsable_commercial'.
     * EF-P6.4 est Should : une liste VIDE est acceptee sans controle.
     *
     * @param  list<array{utilisateur_id: int, part: string}>  $repartitionCommercial
     */
    private function validerCommerciauxDeLaFiliale(JeuHypotheses $jeu, array $repartitionCommercial): void
    {
        if ($repartitionCommercial === []) {
            return;
        }

        $utilisateurIds = array_column($repartitionCommercial, 'utilisateur_id');
        $utilisateurs = Utilisateur::query()->whereIn('id', $utilisateurIds)->get()->keyBy('id');

        foreach ($utilisateurIds as $utilisateurId) {
            $utilisateur = $utilisateurs->get($utilisateurId);

            $estValide = $utilisateur !== null
                && $utilisateur->filiale_id === $jeu->filiale_id
                && $utilisateur->hasAnyRole(['commercial', 'responsable_commercial']);

            if (! $estValide) {
                throw new DonneeInvalideMetier(
                    'commercial_hors_filiale',
                    "L'utilisateur {$utilisateurId} n'appartient pas a la filiale du jeu ou ne porte pas un role commercial."
                );
            }
        }
    }

    /**
     * TROIS CONTROLES DE SOMME (ADR-L6-04), EN DIX-MILLIEMES ENTIERS,
     * JAMAIS EN FLOTTANTS. L'ecart, exprime en dix-milliemes, est NOMME dans
     * le message (docs/calculs.md, meme geste que 'somme_maxima_invalide'
     * en L5).
     *
     * @param  list<array<string, mixed>>  $elements
     */
    private function validerSommeDixMilliemes(array $elements, string $champ, string $code, string $libelle): void
    {
        $somme = 0;

        foreach ($elements as $element) {
            $somme += CalculCascade::enDixMilliemes((string) $element[$champ]);
        }

        if ($somme !== 10000) {
            throw new DonneeInvalideMetier(
                $code,
                "La somme {$libelle} vaut {$somme} dix-milliemes, 10000 attendu (ecart de ".($somme - 10000).')'
            );
        }
    }
}
