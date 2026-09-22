<?php

namespace Modules\Pilotage\Services;

use Modules\Core\Contracts\FournisseurCouvertureDecisionnelle;
use Modules\Pilotage\Models\CritereScoring;

/**
 * RG-P06, EF-P4.7, ADR-L5-06 — valeur PROPOSEE pour un critere de scoring
 * dont source_preremplissage = 'couverture_decisionnelle'. Calculee A LA
 * DEMANDE (PULL), ECRITE NULLE PART : ce qui sera enregistre dans le
 * detail de l'evaluation est l'option CHOISIE par le commercial, jamais
 * cette proposition.
 *
 * Injecte L'INTERFACE Core\Contracts\FournisseurCouvertureDecisionnelle,
 * JAMAIS une implementation : le nom Suivi\Services\SpectreDecisionProvider
 * n'apparait NULLE PART dans ce fichier, sous aucune forme.
 *
 * REGLE DU NULL, NON NEGOCIABLE (ADR-L5-06) : le contrat rend null dans
 * TROIS cas distincts et INDISCERNABLES A DESSEIN — module suivi absent,
 * module inactif pour la filiale, couverture INDEFINIE (spectre vide,
 * somme des poids nulle). DANS LES TROIS CAS : source = 'indisponible',
 * AUCUNE option n'est preselectionnee — en particulier PAS l'option
 * « Aucun », PAS l'option de plus petit rang, PAS de valeur par defaut.
 * null EST « JE NE SAIS PAS », JAMAIS ZERO. '0.0000' RENDU REELLEMENT PAR
 * suivi EST UNE MESURE (source = 'couverture'), et propose l'option
 * « Aucun » comme n'importe quelle autre mesure.
 */
final class PreremplissageCritere
{
    public function __construct(private readonly FournisseurCouvertureDecisionnelle $couverture) {}

    /**
     * @return array{source: string, couverture: string|null, valeur_proposee: int|null}
     */
    public function pourCritere(CritereScoring $critere, int $pisteId): array
    {
        if ($critere->source_preremplissage !== 'couverture_decisionnelle') {
            return $this->indisponible();
        }

        $couverture = $this->couverture->pourPiste($pisteId);

        if ($couverture === null) {
            return $this->indisponible();
        }

        $options = $critere->options()->orderBy('ordre')->get();

        // ADR-L5-06 — un critere de preremplissage qui ne porte pas
        // EXACTEMENT quatre options : AUCUNE proposition. On ne devine pas
        // une correspondance ; proposer au hasard serait pire que ne rien
        // proposer (source reste 'couverture' : la valeur EST connue, elle
        // n'est simplement pas exploitable pour ce critere).
        if ($options->count() !== 4) {
            return ['source' => 'couverture', 'couverture' => $couverture, 'valeur_proposee' => null];
        }

        $palier = $this->palier($couverture);

        return [
            'source' => 'couverture',
            'couverture' => $couverture,
            'valeur_proposee' => $options->get($palier - 1)?->getKey(),
        ];
    }

    /**
     * @return array{source: string, couverture: null, valeur_proposee: null}
     */
    private function indisponible(): array
    {
        return ['source' => 'indisponible', 'couverture' => null, 'valeur_proposee' => null];
    }

    /**
     * RG-P06, ADR-L5-06 — bornes FERMEES : palier 1 « Aucun » (< 25 %),
     * palier 2 « Partiel » ([25 % ; 50 %[), palier 3 « Direct »
     * ([50 % ; 75 %]). Palier 4 « Engage » exige un DECIDEUR DE POIDS 4
     * RENCONTRE : AUCUN contrat de Core\Contracts n'expose cette
     * information a pilotage aujourd'hui (recherche negative sous
     * app/Modules/Core/Contracts) — le palier 4 est donc INATTEIGNABLE en
     * l'etat, et toute couverture > 75 % replie sur le palier 3, lecture
     * CONSERVATRICE deja actee par ADR-L5-06/AMB-L5-02 (« au-dela de 75 %
     * SANS decideur de poids 4 -> Direct »). Signale au rapport de
     * livraison : si un contrat expose un jour ce booleen, cette methode
     * est le SEUL endroit a modifier pour activer le palier 4.
     */
    private function palier(string $couverture): int
    {
        $couvertureE4 = CalculProbabilite::enDixMilliemes($couverture);

        if ($couvertureE4 < 2500) {
            return 1;
        }

        if ($couvertureE4 < 5000) {
            return 2;
        }

        return 3;
    }
}
