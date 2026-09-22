<?php

namespace Modules\Core\Services\Repli;

use Modules\Core\Contracts\ResolveurParametreFiliale;

/**
 * Repli PAR DEFAUT (voir Modules\Core\Contracts\ResolveurParametreFiliale) —
 * lie dans CoreServiceProvider. Le NOM de la classe dit l'etat du systeme :
 * core.parametre_filiale n'existe pas encore, chaque filiale recoit donc le
 * DEFAUT DOCUMENTE de docs/schema-donnees.md (lignes 152 et 156), identique
 * pour toutes tant que la table n'est pas migree.
 */
final class ParametresFilialeParDefaut implements ResolveurParametreFiliale
{
    /**
     * docs/schema-donnees.md ligne 152 : delai_modification_activite_heures,
     * defaut 48.
     */
    private const DELAI_MODIFICATION_ACTIVITE_HEURES_PAR_DEFAUT = 48;

    /**
     * docs/schema-donnees.md ligne 156 : validation_conversion_active,
     * defaut 1 (booleen).
     */
    private const VALIDATION_CONVERSION_ACTIVE_PAR_DEFAUT = true;

    /**
     * docs/schema-donnees.md ligne 157 : delai_compte_non_travaille_jours,
     * defaut 15 (RG-28, EF-5.8).
     */
    private const DELAI_COMPTE_NON_TRAVAILLE_JOURS_PAR_DEFAUT = 15;

    /**
     * docs/schema-donnees.md ligne 162 : duree_comptabilisation_mois,
     * defaut 12 (RG-P13, EF-P5.9).
     */
    private const DUREE_COMPTABILISATION_MOIS_PAR_DEFAUT = 12;

    public function delaiModificationActiviteHeures(int $filialeId): int
    {
        return self::DELAI_MODIFICATION_ACTIVITE_HEURES_PAR_DEFAUT;
    }

    public function validationConversionActive(int $filialeId): bool
    {
        return self::VALIDATION_CONVERSION_ACTIVE_PAR_DEFAUT;
    }

    public function delaiCompteNonTravailleJours(int $filialeId): int
    {
        return self::DELAI_COMPTE_NON_TRAVAILLE_JOURS_PAR_DEFAUT;
    }

    public function dureeComptabilisationMois(int $filialeId): int
    {
        return self::DUREE_COMPTABILISATION_MOIS_PAR_DEFAUT;
    }
}
