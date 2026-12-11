<?php

namespace Modules\Pilotage\Services;

use Modules\Core\Exceptions\DonneeInvalideMetier;

/**
 * RG-P18, ADR-L6-01 — docs/calculs.md § 4. FONCTION PURE : recoit
 * l'objectif, les trois taux et les lignes EN MEMOIRE, rend les lignes de
 * cascade, le total et l'ecart d'arrondi. NE LIT AUCUNE TABLE, N'ECRIT RIEN.
 * C'est ce qui rend POST /pilotage/cascade/simuler (EF-P7.9) gratuit : la
 * meme methode sert la simulation et le calcul persiste.
 *
 * ARITHMETIQUE ENTIERE DE BOUT EN BOUT, SANS EXCEPTION (ADR-L6-01) : sur
 * 3 003 744 combinaisons balayees, l'arithmetique FLOTTANTE diverge de
 * l'entiere dans 27 cas — chaque divergence porte sur le NOMBRE D'AFFAIRES
 * OU D'OFFRES, une unite entiere de volume commercial. float, double,
 * round(), ceil(), floor(), floatval() et les casts Eloquent
 * 'float'/'double'/'decimal:x' sont INTERDITS ICI COMME PARTOUT DANS
 * app/Modules/Pilotage.
 *
 * DEUX PRIMITIVES D'ARRONDI, ET DEUX SEULEMENT, QUI N'EXISTENT NULLE PART
 * AILLEURS DANS LE MODULE (« Aucune reimplementation de ceil, ceilDiv ou
 * demiSup hors de CalculCascade ») :
 *   - ceilDiv(a, b) = intdiv(a + b - 1, b) — SUPERIEUR STRICT, pour tout
 *     VOLUME de la cascade (RG-P18) ;
 *   - demiSup(n, d) = intdiv(2n + d, 2d) — DEMI SUPERIEUR, pour la
 *     repartition d'un MONTANT selon une part (objectif_ligne).
 * Confondre les deux ne produit AUCUNE erreur visible : seulement un
 * objectif de ligne majore d'un franc, ou un volume sous-estime d'une unite.
 *
 * TROIS FACTEURS D'ECHELLE COHABITENT : DIX-MILLIEMES (0..10000) pour les
 * taux et les parts, DIXIEMES pour rdv_moyens_par_offre, ENTIERS NUS pour
 * les montants et les volumes.
 *
 * docs/tests.md § 1 fixe les CINQ lignes de reference (quatre lignes d'offre
 * plus le total) et l'ecart d'arrondi '0.0875', qui sont un CONTRAT : elles
 * ne sont JAMAIS ajustees pour faire passer du code.
 */
final class CalculCascade
{
    /**
     * @param  int  $objectifCa  bigint FCFA (jeu_hypotheses.objectif_ca)
     * @param  string  $tauxClosingDecimal  decimal(5,4) chaine, ex. '0.2500'
     * @param  string  $tauxPisteOffreDecimal  decimal(5,4) chaine
     * @param  string  $rdvMoyensParOffreDecimal  decimal(4,1) chaine, ex. '3.0'
     * @param  list<array{ligne_offre_id: int, part: string, ticket_moyen: int}>  $lignes
     * @return array{
     *     lignes: list<array{ligne_offre_id: int, objectif_ligne: int, affaires: int, offres: int, pipeline_requis: int, rdv_requis: int, pistes_requises: int}>,
     *     total: array{objectif_ligne: int, affaires: int, offres: int, pipeline_requis: int, rdv_requis: int, pistes_requises: int},
     *     ecart: array{fcfa: int, ratio: string}
     * }
     */
    public function calculer(
        int $objectifCa,
        string $tauxClosingDecimal,
        string $tauxPisteOffreDecimal,
        string $rdvMoyensParOffreDecimal,
        array $lignes,
    ): array {
        $tauxClosingE4 = self::enDixMilliemes($tauxClosingDecimal);
        $tauxPisteOffreE4 = self::enDixMilliemes($tauxPisteOffreDecimal);
        $rdvE1 = self::enDixiemes($rdvMoyensParOffreDecimal);

        $lignesCalculees = [];
        $totaux = ['objectif_ligne' => 0, 'affaires' => 0, 'offres' => 0, 'pipeline_requis' => 0, 'rdv_requis' => 0, 'pistes_requises' => 0];
        $sommeAffairesTicket = 0;

        foreach ($lignes as $ligne) {
            $calculee = $this->calculerLigne($ligne, $objectifCa, $tauxClosingE4, $tauxPisteOffreE4, $rdvE1);

            $lignesCalculees[] = $calculee;

            foreach ($totaux as $cle => $valeur) {
                $totaux[$cle] = $valeur + $calculee[$cle];
            }

            $sommeAffairesTicket += $calculee['affaires'] * $ligne['ticket_moyen'];
        }

        $ecartFcfa = $sommeAffairesTicket - $objectifCa;
        $ecartRatioE4 = $objectifCa === 0 ? 0 : self::demiSup($ecartFcfa * 10000, $objectifCa);

        return [
            'lignes' => $lignesCalculees,
            'total' => $totaux,
            'ecart' => [
                'fcfa' => $ecartFcfa,
                'ratio' => self::enChaineQuatreDecimales($ecartRatioE4),
            ],
        ];
    }

    /**
     * RG-P18 — ALGORITHME IMPOSE PAR ADR-L6-01, reproduit tel quel pour
     * chaque hypothese_ligne :
     *   objectif_ligne = demiSup(objectif_ca x part_e4, 10000)
     *   affaires       = ceilDiv(objectif_ligne, ticket_moyen)
     *   offres         = ceilDiv(affaires x 10000, taux_closing_e4)
     *   pipeline_requis = offres x ticket_moyen (produit EXACT, aucun arrondi)
     *   rdv_requis     = ceilDiv(offres x rdv_e1, 10)
     *   pistes_requises = ceilDiv(offres x 10000, taux_piste_offre_e4)
     *
     * @param  array{ligne_offre_id: int, part: string, ticket_moyen: int}  $ligne
     * @return array{ligne_offre_id: int, objectif_ligne: int, affaires: int, offres: int, pipeline_requis: int, rdv_requis: int, pistes_requises: int}
     */
    private function calculerLigne(array $ligne, int $objectifCa, int $tauxClosingE4, int $tauxPisteOffreE4, int $rdvE1): array
    {
        $partE4 = self::enDixMilliemes($ligne['part']);
        $ticketMoyen = $ligne['ticket_moyen'];

        $objectifLigne = self::demiSup($objectifCa * $partE4, 10000);
        $affaires = self::ceilDiv($objectifLigne, $ticketMoyen);
        $offres = self::ceilDiv($affaires * 10000, $tauxClosingE4);
        $pipelineRequis = $offres * $ticketMoyen;
        $rdvRequis = self::ceilDiv($offres * $rdvE1, 10);
        $pistesRequises = self::ceilDiv($offres * 10000, $tauxPisteOffreE4);

        return [
            'ligne_offre_id' => $ligne['ligne_offre_id'],
            'objectif_ligne' => $objectifLigne,
            'affaires' => $affaires,
            'offres' => $offres,
            'pipeline_requis' => $pipelineRequis,
            'rdv_requis' => $rdvRequis,
            'pistes_requises' => $pistesRequises,
        ];
    }

    /**
     * ADR-L6-01 — SUPERIEUR STRICT, pour tout VOLUME de la cascade (RG-P18).
     * JAMAIS (int) ceil($a / $b) : c'est exactement la forme qui produit les
     * 27 divergences mesurees.
     */
    public static function ceilDiv(int $a, int $b): int
    {
        return intdiv($a + $b - 1, $b);
    }

    /**
     * ADR-L6-01 — DEMI SUPERIEUR, pour la repartition d'un MONTANT selon une
     * part. Un objectif reparti n'est pas un volume : il ne se majore pas.
     */
    public static function demiSup(int $n, int $d): int
    {
        return intdiv(2 * $n + $d, 2 * $d);
    }

    /**
     * ADR-L6-01 — UNIQUE conversion chaine -> entier des TAUX/PARTS
     * (dix-milliemes) de tout le module. Parse par expression reguliere,
     * N'APPELLE JAMAIS floatval().
     */
    public static function enDixMilliemes(string $decimal): int
    {
        if (preg_match('/^\d+\.\d{4}$/', $decimal) !== 1) {
            throw new DonneeInvalideMetier(
                'format_taux_invalide',
                "Le taux ou la part '{$decimal}' ne respecte pas le format attendu a quatre decimales (ADR-L6-01)."
            );
        }

        [$entier, $fraction] = explode('.', $decimal);

        return ((int) $entier) * 10000 + (int) $fraction;
    }

    /**
     * ADR-L6-01 — UNIQUE conversion chaine -> entier de rdv_moyens_par_offre
     * (dixiemes) de tout le module. Parse par expression reguliere, N'APPELLE
     * JAMAIS floatval().
     */
    public static function enDixiemes(string $decimal): int
    {
        if (preg_match('/^\d+\.\d{1}$/', $decimal) !== 1) {
            throw new DonneeInvalideMetier(
                'format_rdv_moyens_invalide',
                "La valeur '{$decimal}' ne respecte pas le format attendu a une decimale (ADR-L6-01)."
            );
        }

        [$entier, $fraction] = explode('.', $decimal);

        return ((int) $entier) * 10 + (int) $fraction;
    }

    /**
     * standards.taux_parts_et_poids.conversion_des_pourcentages_de_parametre
     * — PIEGE NOMME : core_parametre_filiale stocke 'seuil_ecart_hypothese_pct'
     * et 'seuil_ecart_alerte_pct' en valeur textuelle '10', qui signifie DIX
     * POUR CENT, soit le ratio 0,1000, soit 1000 dix-milliemes. La conversion
     * est donc pct_e4 = valeur x 100, et JAMAIS valeur x 10000. UNIQUE methode
     * de conversion de tout le module (Pilotage\Services\ValeursObservees
     * l'appelle, ne la reimplemente pas), testee sur '10', '0.5' et '100'.
     */
    public static function convertirPourcentageEnDixMilliemes(string $pourcentage): int
    {
        if (preg_match('/^(\d+)(?:\.(\d{1,2}))?$/', $pourcentage, $correspondances) !== 1) {
            throw new DonneeInvalideMetier(
                'format_pourcentage_invalide',
                "Le pourcentage '{$pourcentage}' ne respecte pas le format attendu (au plus deux decimales)."
            );
        }

        $entier = (int) $correspondances[1];
        $fraction = str_pad($correspondances[2] ?? '', 2, '0');

        return $entier * 100 + (int) $fraction;
    }

    /**
     * ADR-L6-01 — rend un dix-milliemes en CHAINE a quatre decimales, jamais
     * un nombre JSON : le serveur expose '0.0875', jamais '8,75 %'.
     */
    private static function enChaineQuatreDecimales(int $dixMillemes): string
    {
        return sprintf('%d.%04d', intdiv($dixMillemes, 10000), $dixMillemes % 10000);
    }
}
