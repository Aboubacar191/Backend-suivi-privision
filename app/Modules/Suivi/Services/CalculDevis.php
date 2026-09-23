<?php

namespace Modules\Suivi\Services;

use Modules\Core\Exceptions\DonneeInvalideMetier;

/**
 * ARCHI-L4 § ADR-L4-01 — RG-34 : « Arrondi a l'unite FCFA a chaque ligne,
 * puis somme. Jamais l'inverse. » TVA agregee PAR TAUX DISTINCT, sur la base
 * APRES remise globale (decision MOA du 17/09/2026, sous reserve
 * expert-comptable).
 *
 * ARITHMETIQUE ENTIERE IMPOSEE, algorithme reproduit TEL QUEL depuis
 * ARCHI-L4 : facteur d'echelle 10^6 pour la ligne, 10^4 pour la remise
 * globale et pour la TVA. INTERDITS ABSOLUS SUR CE FICHIER : float, double,
 * round(), floatval(), number_format(), cast (float), 'decimal:N'. Mesure du
 * 17/09/2026 : le flottant diverge de l'exact dans 177 cas sur 84 000
 * combinaisons realistes, toujours d'un franc en moins ; et q x prix x 10000
 * bascule silencieusement en `double` a 1.0E+19 sans avertissement. LA GARDE
 * DE DEBORDEMENT (methode borneAdmissible()) precede TOUTE multiplication et
 * ne peut pas deborder elle-meme : elle divise, elle ne multiplie pas.
 *
 * QUATRE LECTURES TRANCHEES PAR ARCHI-L4 (ADR-L4-01, decisions d'architecte
 * sur des points metier, signalees a la MOA) : (a) la remise globale
 * s'applique LIGNE PAR LIGNE avec son propre arrondi, jamais au total ; (b)
 * la TVA se calcule sur la base APRES remise globale ; (c) la remise globale
 * et la TVA ne s'appliquent JAMAIS aux lignes RECURRENTES ; (d) une ligne
 * recurrente de periodicite ANNUELLE est ramenee au MOIS par
 * intdiv(2 x total + 12, 24).
 *
 * UNE LIGNE EST RECURRENTE SI ET SEULEMENT SI article_id IS NOT NULL ET
 * article.recurrent (ADR-L4-01) : ce service ne lit JAMAIS le catalogue
 * lui-meme (RG-30, ADR-L4-03) — l'appelant lui fournit 'recurrent' et
 * 'periodicite' deja resolus.
 */
class CalculDevis
{
    private const ECHELLE_LIGNE = 2_000_000;

    private const ARRONDI_LIGNE = 1_000_000;

    private const ECHELLE_GLOBALE = 20_000;

    private const ARRONDI_GLOBALE = 10_000;

    private const DIVISEUR_BORNE = 20_000; // = ECHELLE_LIGNE / 100, ecrit en litteral pour n'introduire aucune division a virgule

    /**
     * RG-34 — calcule le total_ht d'UNE ligne, arrondi a l'unite FCFA. Ni
     * la remise globale ni la TVA n'interviennent ici (elles sont
     * appliquees ensuite, sur la base APRES remise globale).
     *
     * @param  string  $quantite  chaine decimale a deux decimales ('3.33')
     * @param  int  $prixUnitaireHt  entier FCFA
     * @param  string  $remisePct  chaine decimale a deux decimales ('10.00')
     */
    public function calculerLigne(string $quantite, int $prixUnitaireHt, string $remisePct): int
    {
        $q = $this->centiemes($quantite);
        $r = $this->centiemes($remisePct);

        $this->garantirBornes($q, $prixUnitaireHt);

        return intdiv(2 * $q * $prixUnitaireHt * (10_000 - $r) + self::ARRONDI_LIGNE, self::ECHELLE_LIGNE);
    }

    /**
     * RG-34 — calcule les totaux d'un devis a partir de ses lignes DEJA
     * CALCULEES a la ligne (calculerLigne) et de la remise globale de
     * l'en-tete.
     *
     * @param  list<array{total_ht: int, taux_tva: string, recurrent: bool, periodicite: ?string}>  $lignes
     * @return array{total_ht: int, total_tva: int, total_ttc: int, total_recurrent_mensuel_ht: int}
     */
    public function calculerTotaux(array $lignes, string $remiseGlobale): array
    {
        $rg = $this->centiemes($remiseGlobale);

        $totalHt = 0;
        $totalRecurrentMensuel = 0;
        /** @var array<int, int> $baseParTaux */
        $baseParTaux = [];

        foreach ($lignes as $ligne) {
            if ($ligne['recurrent']) {
                $totalRecurrentMensuel += $this->ramenerAuMois($ligne['total_ht'], $ligne['periodicite']);

                continue;
            }

            $base = $this->appliquerRemiseGlobale($ligne['total_ht'], $rg);
            $totalHt += $base;

            $t = $this->centiemes($ligne['taux_tva']);
            $baseParTaux[$t] = ($baseParTaux[$t] ?? 0) + $base;
        }

        $totalTva = 0;
        foreach ($baseParTaux as $t => $base) {
            $totalTva += intdiv(2 * $base * $t + self::ARRONDI_GLOBALE, self::ECHELLE_GLOBALE);
        }

        return [
            'total_ht' => $totalHt,
            'total_tva' => $totalTva,
            'total_ttc' => $totalHt + $totalTva,
            'total_recurrent_mensuel_ht' => $totalRecurrentMensuel,
        ];
    }

    /**
     * ADR-L4-01, lecture (a) — remise globale appliquee ligne par ligne,
     * avec son propre arrondi a l'unite.
     */
    private function appliquerRemiseGlobale(int $ligneTotalHt, int $remiseGlobaleCentiemes): int
    {
        return intdiv(2 * $ligneTotalHt * (10_000 - $remiseGlobaleCentiemes) + self::ARRONDI_GLOBALE, self::ECHELLE_GLOBALE);
    }

    /**
     * ADR-L4-01, lecture (d) — une periodicite ANNUELLE est ramenee au
     * mois ; une periodicite MENSUELLE (ou une absence, cas exclu par le
     * CHECK chk_article_recurrent_periodicite) est deja un montant mensuel.
     */
    private function ramenerAuMois(int $totalLigne, ?string $periodicite): int
    {
        if ($periodicite === 'annuel') {
            return intdiv(2 * $totalLigne + 12, 24);
        }

        return $totalLigne;
    }

    /**
     * ADR-L4-01 — GARDE DE DEBORDEMENT, une COMPARAISON qui precede toute
     * multiplication et qui ne peut pas deborder elle-meme (elle divise, ne
     * multiplie pas). Mesure du 17/09/2026 : sans elle, q x prix x 10000
     * bascule silencieusement en `double` des que le montant devient grand.
     */
    private function garantirBornes(int $quantiteCentiemes, int $prixUnitaireHt): void
    {
        $borne = intdiv(intdiv(PHP_INT_MAX - self::ARRONDI_LIGNE, self::DIVISEUR_BORNE), max($prixUnitaireHt, 1));

        if ($quantiteCentiemes > $borne) {
            throw new DonneeInvalideMetier(
                'montant_ligne_hors_bornes',
                'La quantite et le prix unitaire de cette ligne depassent la borne admissible du calcul entier (ADR-L4-01).'
            );
        }
    }

    /**
     * RG-34, API-L4 components.schemas.VentilationTva — UNE ligne par TAUX
     * DE TVA DISTINCT, sur la base APRES remise globale : EXPOSE le detail
     * par taux que calculerTotaux() agrege en un seul total_tva, avec LA
     * MEME ARITHMETIQUE (memes constantes ECHELLE_GLOBALE/ARRONDI_GLOBALE,
     * meme appliquerRemiseGlobale()) — jamais une seconde formule qui
     * pourrait diverger de celle du total. Triee par taux CROISSANT.
     * '0.00' est une ligne LEGITIME (base exoneree, montant_tva 0) : elle
     * n'est PAS filtree.
     *
     * Ajout MISSION BACKEND-L4b : CalculDevis::calculerTotaux() (fige,
     * ADR-L4-01) n'est PAS modifiee — cette methode est additive et
     * n'altere ni sa signature ni son comportement.
     *
     * @param  list<array{total_ht: int, taux_tva: string, recurrent: bool, periodicite: ?string}>  $lignes
     * @return list<array{taux_tva: string, base_ht: int, montant_tva: int}>
     */
    public function calculerVentilationTva(array $lignes, string $remiseGlobale): array
    {
        $rg = $this->centiemes($remiseGlobale);

        /** @var array<int, int> $baseParTaux */
        $baseParTaux = [];

        foreach ($lignes as $ligne) {
            if ($ligne['recurrent']) {
                continue;
            }

            $base = $this->appliquerRemiseGlobale($ligne['total_ht'], $rg);
            $t = $this->centiemes($ligne['taux_tva']);
            $baseParTaux[$t] = ($baseParTaux[$t] ?? 0) + $base;
        }

        ksort($baseParTaux);

        $ventilation = [];
        foreach ($baseParTaux as $t => $base) {
            $ventilation[] = [
                'taux_tva' => $this->formatTaux($t),
                'base_ht' => $base,
                'montant_tva' => intdiv(2 * $base * $t + self::ARRONDI_GLOBALE, self::ECHELLE_GLOBALE),
            ];
        }

        return $ventilation;
    }

    /**
     * Inverse de centiemes() : formate un entier CENTIEMES DE POUR-CENT en
     * chaine decimale a deux decimales ('18.00'), sans division a virgule
     * (division entiere + modulo uniquement, ADR-L4-01).
     */
    private function formatTaux(int $centiemes): string
    {
        return sprintf('%d.%02d', intdiv($centiemes, 100), $centiemes % 100);
    }

    /**
     * Convertit une chaine decimale a DEUX decimales ('18.00', '3.33', '0')
     * en entier CENTIEMES, SANS flottant (pas de floatval, pas de cast
     * (float)) : decoupage de chaine et conversion entiere uniquement.
     * Toutes les grandeurs converties ici (quantite, taux, remises) sont
     * positives ou nulles par contrainte de base — aucun signe a traiter.
     */
    private function centiemes(string $valeur): int
    {
        [$entier, $decimales] = array_pad(explode('.', trim($valeur), 2), 2, '0');
        $decimales = str_pad(substr($decimales, 0, 2), 2, '0');

        return ((int) $entier) * 100 + (int) $decimales;
    }
}
