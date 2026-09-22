<?php

namespace Modules\Suivi\Services;

use Modules\Core\Models\Devis;
use Modules\Core\Models\Utilisateur;

/**
 * ARCHI-L4 § ADR-L4-04 — RG-31 : QUATRE declencheurs de validation. Rend la
 * liste de CODES (jamais une phrase libre, ARCHI-L4 standards.
 * motifs_de_declenchement_RG_31) et les NIVEAUX requis.
 *
 * TAUX AUTORISE D'UNE LIGNE — lecture d'architecte imposee (AMB-L4-03) :
 * MINIMUM des valeurs NON NULLES parmi core.utilisateur.taux_remise_max de
 * l'AUTEUR DU DEVIS et suivi.article.remise_max de l'article de la ligne. Si
 * taux_remise_max est NULL, le taux autorise vaut ZERO — NULL NE SIGNIFIE
 * PAS « AUCUNE LIMITE ».
 *
 * Ce service NE LIT NI N'ECRIT AUCUNE LIGNE : il recoit des tableaux deja
 * resolus (aucun acces base ici, pour rester dans le perimetre
 * couverture_services_de_calcul = 100 %). La lecture des SEUILS de la
 * filiale est deleguee a Suivi\Services\ParametreFiliale.
 */
class ControleRemise
{
    public function __construct(private readonly ParametreFiliale $parametreFiliale) {}

    /**
     * @param  list<array{article_id: ?int, prix_unitaire_ht: int, remise_pct: string, prix_plancher: ?int, remise_max: ?string}>  $lignes
     * @return array{motifs: list<string>, niveaux: list<int>}
     */
    public function evaluer(Devis $devis, Utilisateur $auteur, array $lignes, int $totalHt): array
    {
        $motifs = [];

        foreach ($lignes as $ligne) {
            if ($this->remiseSuperieureAuTauxAutorise($auteur, $ligne)) {
                $motifs[] = 'remise_superieure_au_taux_autorise';
            }

            if ($this->prixSousLePlancher($ligne)) {
                $motifs[] = 'prix_sous_le_plancher';
            }

            if ($ligne['article_id'] === null) {
                $motifs[] = 'ligne_hors_catalogue';
            }
        }

        $seuils = $this->parametreFiliale->seuilsValidationDevis($devis->filiale_id);

        if ($totalHt > $seuils['niveau_1']) {
            $motifs[] = 'total_superieur_au_seuil_1';
        }

        if ($totalHt > $seuils['niveau_2']) {
            $motifs[] = 'total_superieur_au_seuil_2';
        }

        $motifs = array_values(array_unique($motifs));

        return ['motifs' => $motifs, 'niveaux' => $this->niveauxRequis($motifs)];
    }

    /**
     * @param  list<string>  $motifs
     * @return list<int>
     */
    private function niveauxRequis(array $motifs): array
    {
        if ($motifs === []) {
            return [];
        }

        return in_array('total_superieur_au_seuil_2', $motifs, true) ? [1, 2] : [1];
    }

    /**
     * @param  array{prix_unitaire_ht: int, remise_pct: string, remise_max: ?string}  $ligne
     */
    private function remiseSuperieureAuTauxAutorise(Utilisateur $auteur, array $ligne): bool
    {
        $tauxAutorise = $this->tauxAutorise($auteur, $ligne['remise_max']);

        return $this->centiemes($ligne['remise_pct']) > $tauxAutorise;
    }

    private function tauxAutorise(Utilisateur $auteur, ?string $remiseMaxArticle): int
    {
        $tauxAuteur = $auteur->taux_remise_max !== null
            ? $this->centiemes((string) $auteur->taux_remise_max)
            : 0;

        if ($remiseMaxArticle === null) {
            return $tauxAuteur;
        }

        return min($tauxAuteur, $this->centiemes($remiseMaxArticle));
    }

    /**
     * @param  array{article_id: ?int, prix_unitaire_ht: int, prix_plancher: ?int}  $ligne
     */
    private function prixSousLePlancher(array $ligne): bool
    {
        return $ligne['article_id'] !== null
            && $ligne['prix_plancher'] !== null
            && $ligne['prix_unitaire_ht'] < $ligne['prix_plancher'];
    }

    /**
     * Meme conversion sans flottant que Suivi\Services\CalculDevis
     * (ADR-L4-01) : decoupage de chaine, aucun floatval().
     */
    private function centiemes(string $valeur): int
    {
        [$entier, $decimales] = array_pad(explode('.', trim($valeur), 2), 2, '0');
        $decimales = str_pad(substr($decimales, 0, 2), 2, '0');

        return ((int) $entier) * 100 + (int) $decimales;
    }
}
