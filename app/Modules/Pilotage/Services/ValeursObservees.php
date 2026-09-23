<?php

namespace Modules\Pilotage\Services;

use Modules\Core\Contracts\ResolveurParametreFiliale;
use Modules\Pilotage\Models\JeuHypotheses;
use Modules\Pilotage\Models\SuiviPeriode;

/**
 * EF-P6.8, RG-P19 — les QUATRE valeurs observees face aux hypotheses
 * saisies, et leur ecart. DERIVE A LA LECTURE (ADR-L6-03), a partir des
 * lignes DEJA PERSISTEES de pilotage.suivi_periode : aucune requete
 * supplementaire sur core.
 *
 * REGLE DU NULL (ADR-L5-06, reprise mot pour mot par ADR-L6-03) : un ratio
 * dont le DENOMINATEUR EST NUL rend null, JAMAIS zero — un taux de closing
 * observe sur ZERO offre emise est null, jamais 0,0000, car un taux nul
 * signifierait « on a emis des offres et rien signe », ce qui est une
 * information opposee.
 *
 * NE MODIFIE JAMAIS UNE HYPOTHESE (RG-P19 : « les hypotheses saisies et les
 * valeurs observees coexistent SANS SUBSTITUTION AUTOMATIQUE »).
 *
 * ARITHMETIQUE ENTIERE (ADR-L6-01) : toute division est un demiSup
 * (arrondi au plus proche, en dix-milliemes ou en dixiemes selon la
 * grandeur), jamais un flottant.
 */
final class ValeursObservees
{
    public function __construct(private readonly ResolveurParametreFiliale $parametres) {}

    /**
     * @return array{
     *     ticket_moyen: array{hypothese: int, observe: int|null, ecart_pct: string|null, seuil_franchi: bool},
     *     taux_closing: array{hypothese: string, observe: string|null, ecart_pct: string|null, seuil_franchi: bool},
     *     rdv_moyens_par_offre: array{hypothese: string, observe: string|null, ecart_pct: string|null, seuil_franchi: bool},
     *     taux_piste_offre: array{hypothese: string, observe: string|null, ecart_pct: string|null, seuil_franchi: bool}
     * }
     */
    public function pourJeu(JeuHypotheses $jeu): array
    {
        $totaux = $this->totauxRealises($jeu);
        $seuilE4 = CalculCascade::convertirPourcentageEnDixMilliemes($this->parametres->seuilEcartHypothesePct($jeu->filiale_id));

        return [
            'ticket_moyen' => $this->comparerMontant(
                hypothese: $this->ticketMoyenHypothese($jeu),
                observeNumerateur: $totaux['ca_signe'],
                observeDenominateur: $totaux['affaires'],
                seuilE4: $seuilE4,
            ),
            'taux_closing' => $this->comparerTaux(
                hypotheseDecimal: $jeu->taux_closing,
                observeNumerateur: $totaux['affaires'],
                observeDenominateur: $totaux['offres_emises'],
                seuilE4: $seuilE4,
            ),
            'rdv_moyens_par_offre' => $this->comparerRdvMoyens(
                hypotheseDecimal: $jeu->rdv_moyens_par_offre,
                observeNumerateur: $totaux['rdv_effectues'],
                observeDenominateur: $totaux['offres_emises'],
                seuilE4: $seuilE4,
            ),
            'taux_piste_offre' => $this->comparerTaux(
                hypotheseDecimal: $jeu->taux_piste_offre,
                observeNumerateur: $totaux['offres_emises'],
                observeDenominateur: $totaux['pistes_qualifiees'],
                seuilE4: $seuilE4,
            ),
        ];
    }

    /**
     * @return array{ca_signe: int, affaires: int, offres_emises: int, rdv_effectues: int, pistes_qualifiees: int}
     */
    private function totauxRealises(JeuHypotheses $jeu): array
    {
        $lignes = SuiviPeriode::query()
            ->where('jeu_id', $jeu->getKey())
            ->get(['ca_signe', 'affaires', 'offres_emises', 'rdv_effectues', 'pistes_qualifiees']);

        $totaux = ['ca_signe' => 0, 'affaires' => 0, 'offres_emises' => 0, 'rdv_effectues' => 0, 'pistes_qualifiees' => 0];

        foreach ($lignes as $ligne) {
            $totaux['ca_signe'] += $ligne->ca_signe;
            $totaux['affaires'] += $ligne->affaires;
            $totaux['offres_emises'] += $ligne->offres_emises;
            $totaux['rdv_effectues'] += $ligne->rdv_effectues;
            $totaux['pistes_qualifiees'] += $ligne->pistes_qualifiees;
        }

        return $totaux;
    }

    /**
     * INTERPRETATION D'ARCHITECTE, TRACEE (a defaut d'une formule nommee au
     * corpus pour un « ticket moyen du jeu ») : moyenne des tickets moyens
     * des lignes d'offre, PONDEREE par leur part, en DIX-MILLIEMES ENTIERS.
     */
    private function ticketMoyenHypothese(JeuHypotheses $jeu): int
    {
        $sommePonderee = 0;

        foreach ($jeu->lignes as $ligne) {
            $sommePonderee += $ligne->ticket_moyen * CalculCascade::enDixMilliemes($ligne->part);
        }

        return intdiv($sommePonderee, 10000);
    }

    /**
     * @return array{hypothese: int, observe: int|null, ecart_pct: string|null, seuil_franchi: bool}
     */
    private function comparerMontant(int $hypothese, int $observeNumerateur, int $observeDenominateur, int $seuilE4): array
    {
        if ($observeDenominateur === 0) {
            return ['hypothese' => $hypothese, 'observe' => null, 'ecart_pct' => null, 'seuil_franchi' => false];
        }

        $observe = CalculCascade::demiSup($observeNumerateur, $observeDenominateur);

        return $this->assemblerEcart($hypothese, $observe, $seuilE4);
    }

    /**
     * @return array{hypothese: string, observe: string|null, ecart_pct: string|null, seuil_franchi: bool}
     */
    private function comparerTaux(string $hypotheseDecimal, int $observeNumerateur, int $observeDenominateur, int $seuilE4): array
    {
        $hypotheseE4 = CalculCascade::enDixMilliemes($hypotheseDecimal);

        if ($observeDenominateur === 0) {
            return ['hypothese' => $hypotheseDecimal, 'observe' => null, 'ecart_pct' => null, 'seuil_franchi' => false];
        }

        $observeE4 = CalculCascade::demiSup($observeNumerateur * 10000, $observeDenominateur);
        $resultat = $this->assemblerEcart($hypotheseE4, $observeE4, $seuilE4);

        return [
            'hypothese' => $hypotheseDecimal,
            'observe' => self::formaterE4($observeE4),
            'ecart_pct' => $resultat['ecart_pct'],
            'seuil_franchi' => $resultat['seuil_franchi'],
        ];
    }

    /**
     * @return array{hypothese: string, observe: string|null, ecart_pct: string|null, seuil_franchi: bool}
     */
    private function comparerRdvMoyens(string $hypotheseDecimal, int $observeNumerateur, int $observeDenominateur, int $seuilE4): array
    {
        $hypotheseE1 = CalculCascade::enDixiemes($hypotheseDecimal);

        if ($observeDenominateur === 0) {
            return ['hypothese' => $hypotheseDecimal, 'observe' => null, 'ecart_pct' => null, 'seuil_franchi' => false];
        }

        $observeE1 = CalculCascade::demiSup($observeNumerateur * 10, $observeDenominateur);
        // L'ecart se calcule en dix-milliemes pour rester comparable au
        // seuil (lui-meme un pourcentage), quelle que soit l'echelle de la
        // grandeur observee.
        $resultat = $this->assemblerEcart($hypotheseE1 * 1000, $observeE1 * 1000, $seuilE4);

        return [
            'hypothese' => $hypotheseDecimal,
            'observe' => sprintf('%d.%01d', intdiv($observeE1, 10), $observeE1 % 10),
            'ecart_pct' => $resultat['ecart_pct'],
            'seuil_franchi' => $resultat['seuil_franchi'],
        ];
    }

    /**
     * @return array{hypothese: int, observe: int, ecart_pct: string, seuil_franchi: bool}
     */
    private function assemblerEcart(int $hypothese, int $observe, int $seuilE4): array
    {
        $ecartAbsolu = abs($observe - $hypothese);
        $ecartPctE4 = $hypothese === 0 ? 0 : CalculCascade::demiSup($ecartAbsolu * 10000, abs($hypothese));

        return [
            'hypothese' => $hypothese,
            'observe' => $observe,
            'ecart_pct' => self::formaterE4($ecartPctE4),
            'seuil_franchi' => $ecartPctE4 > $seuilE4,
        ];
    }

    private static function formaterE4(int $dixMillemes): string
    {
        return sprintf('%d.%04d', intdiv($dixMillemes, 10000), $dixMillemes % 10000);
    }
}
