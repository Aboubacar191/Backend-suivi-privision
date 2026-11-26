<?php

namespace Modules\Suivi\Services;

use Modules\Core\Exceptions\ConflitDonnees;
use Modules\Core\Models\ParametreFiliale as ParametreFilialeModele;

/**
 * ARCHI-L4 § ADR-L4-04 — RG-31 : lecture des DEUX seuils de validation d'un
 * devis, SANS AUCUNE BRANCHE DE DEFAUT. « Les deux seuils n'ont pas de
 * defaut : leur absence doit LEVER, jamais supposer » (docs/schema-donnees.md
 * lignes 158-159, 174-176). Un defaut suppose rendrait RG-31 muette
 * (silence jamais declenche) ou abandonnerait le circuit (silence toujours
 * declenche) : les deux sont pires que l'erreur explicite.
 *
 * x-codes-erreur-et-producteurs (API-L4) : « Modules\Suivi\Services\
 * ControleRemise via Modules\Suivi\Services\ParametreFiliale — AUCUNE
 * branche de defaut ».
 */
class ParametreFiliale
{
    private const CLE_NIVEAU_1 = 'seuil_validation_devis_niveau_1';

    private const CLE_NIVEAU_2 = 'seuil_validation_devis_niveau_2';

    private const CLE_LIGNES_LIBRES_AUTORISEES = 'lignes_libres_autorisees';

    /**
     * docs/schema-donnees.md ligne 160 : defaut documente '1' (autorisees).
     * A LA DIFFERENCE DES DEUX SEUILS DE RG-31, CETTE CLE A UN DEFAUT : son
     * absence ne bloque rien, elle se comporte comme si la filiale n'avait
     * jamais restreint les lignes libres (ARCHI-L4 conventions.
     * services_imposes — ParametreFiliale applique « les defauts documentes
     * pour les onze cles qui en ont un »).
     */
    private const DEFAUT_LIGNES_LIBRES_AUTORISEES = true;

    /**
     * EF-11.2, RG-31 (declencheur « ligne_hors_catalogue ») — MISSION
     * BACKEND-L4b : ajout ADDITIF, seuilsValidationDevis() n'est pas
     * modifiee. Lu par Modules\Suivi\Services\LigneDevis::remplacer avant
     * d'accepter une ligne SANS article_id.
     */
    public function lignesLibresAutorisees(int $filialeId): bool
    {
        $valeur = ParametreFilialeModele::query()
            ->where('filiale_id', $filialeId)
            ->where('cle', self::CLE_LIGNES_LIBRES_AUTORISEES)
            ->value('valeur');

        if ($valeur === null) {
            return self::DEFAUT_LIGNES_LIBRES_AUTORISEES;
        }

        return $valeur === '1';
    }

    /**
     * RG-31 — retourne les deux seuils, en FCFA entiers (regle 6 de
     * CLAUDE.md). Les valeurs de core_parametre_filiale sont contraintes en
     * base a des chaines tout-chiffres pour le type 'entier'/'montant'
     * (chk_parametre_filiale_valeur_entier) : la conversion (int) est donc
     * sans risque de flottant, ce n'est PAS un floatval().
     *
     * @return array{niveau_1: int, niveau_2: int}
     */
    public function seuilsValidationDevis(int $filialeId): array
    {
        $lignes = ParametreFilialeModele::query()
            ->where('filiale_id', $filialeId)
            ->whereIn('cle', [self::CLE_NIVEAU_1, self::CLE_NIVEAU_2])
            ->pluck('valeur', 'cle');

        if (! $lignes->has(self::CLE_NIVEAU_1) || ! $lignes->has(self::CLE_NIVEAU_2)) {
            throw new ConflitDonnees(
                'seuil_validation_devis_absent',
                "La filiale #{$filialeId} n'a pas les deux seuils de validation de devis configurés (RG-31)."
            );
        }

        $niveau1 = (int) $lignes->get(self::CLE_NIVEAU_1);
        $niveau2 = (int) $lignes->get(self::CLE_NIVEAU_2);

        if ($niveau2 <= $niveau1) {
            throw new ConflitDonnees(
                'seuils_validation_incoherents',
                "La filiale #{$filialeId} a un seuil de niveau 2 ({$niveau2}) inférieur ou égal au seuil de niveau 1 ({$niveau1})."
            );
        }

        return ['niveau_1' => $niveau1, 'niveau_2' => $niveau2];
    }
}
