<?php

namespace Modules\Core\Services\Repli;

use LogicException;
use Modules\Core\Contracts\ResolveurParametreFiliale;

/**
 * ADR-L6-08 : LE DEFAUT COMPOSE. Cette classe N'EST PLUS le repli UNIQUE
 * (core_parametre_filiale est migree depuis L4 et lue par
 * Modules\Core\Services\ParametresFilialeEnBase, liee dans
 * CoreServiceProvider), mais elle SUBSISTE comme source des defauts
 * DOCUMENTES de docs/schema-donnees.md (lignes 145-165) : c'est elle que
 * ParametresFilialeEnBase interroge quand la ligne d'une filiale est
 * ABSENTE. Le NOM ne dit plus « la table n'existe pas », il dit « la valeur
 * documentee quand rien n'a ete regle ».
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

    /**
     * docs/schema-donnees.md ligne 163 : delai_score_perime_jours, defaut
     * 30 (RG-P07, EF-P4.6). ADR-L6-08 clot BUG-L5-03.
     */
    private const DELAI_SCORE_PERIME_JOURS_PAR_DEFAUT = 30;

    /**
     * docs/schema-donnees.md ligne 153 : delai_piste_dormante_jours, defaut
     * 30 (RG-17, EF-13.4). L7d.
     */
    private const DELAI_PISTE_DORMANTE_JOURS_PAR_DEFAUT = 30;

    /**
     * docs/schema-donnees.md ligne 154 : delai_relance_avant_echeance_jours,
     * defaut 3 (EF-2.6, EF-13.2). L7d.
     */
    private const DELAI_RELANCE_AVANT_ECHEANCE_JOURS_PAR_DEFAUT = 3;

    /**
     * docs/schema-donnees.md ligne 164 : seuil_ecart_hypothese_pct, defaut
     * '10' — DIX POUR CENT (EF-P6.8). CHAINE, jamais un flottant.
     */
    private const SEUIL_ECART_HYPOTHESE_PCT_PAR_DEFAUT = '10';

    /**
     * docs/schema-donnees.md ligne 165 : seuil_ecart_alerte_pct, defaut
     * '10' — DIX POUR CENT (EF-P7.7). CHAINE, jamais un flottant.
     */
    private const SEUIL_ECART_ALERTE_PCT_PAR_DEFAUT = '10';

    /**
     * docs/schema-donnees.md ligne 155 : delai_client_ancien_mois, defaut
     * 24 (RG-26, EF-4.6). Mission dev-backend (ecrans 95/96/97).
     */
    private const DELAI_CLIENT_ANCIEN_MOIS_PAR_DEFAUT = 24;

    /**
     * docs/schema-donnees.md ligne 160 : lignes_libres_autorisees, defaut
     * vrai (EF-11.2). Mission dev-backend (ecrans 95/96/97).
     */
    private const LIGNES_LIBRES_AUTORISEES_PAR_DEFAUT = true;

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

    public function seuilEcartHypothesePct(int $filialeId): string
    {
        return self::SEUIL_ECART_HYPOTHESE_PCT_PAR_DEFAUT;
    }

    public function seuilEcartAlertePct(int $filialeId): string
    {
        return self::SEUIL_ECART_ALERTE_PCT_PAR_DEFAUT;
    }

    public function delaiScorePerimeJours(int $filialeId): int
    {
        return self::DELAI_SCORE_PERIME_JOURS_PAR_DEFAUT;
    }

    public function delaiPisteDormanteJours(int $filialeId): int
    {
        return self::DELAI_PISTE_DORMANTE_JOURS_PAR_DEFAUT;
    }

    public function delaiRelanceAvantEcheanceJours(int $filialeId): int
    {
        return self::DELAI_RELANCE_AVANT_ECHEANCE_JOURS_PAR_DEFAUT;
    }

    public function delaiClientAncienMois(int $filialeId): int
    {
        return self::DELAI_CLIENT_ANCIEN_MOIS_PAR_DEFAUT;
    }

    public function lignesLibresAutorisees(int $filialeId): bool
    {
        return self::LIGNES_LIBRES_AUTORISEES_PAR_DEFAUT;
    }

    /**
     * CHOIX RETENU (documente, voir ResolveurParametreFiliale et
     * docs/schema-donnees.md lignes 174-176) : seuil_validation_devis_niveau_1
     * et _2 N'ONT AUCUN DEFAUT DOCUMENTE, a la difference des onze autres
     * cles de la liste blanche. Plutot que de retirer ces deux methodes de
     * l'interface (ce qui casserait la symetrie « une methode par cle » du
     * contrat ResolveurParametreFiliale, deja utilisee ailleurs), ou de
     * rendre ici une fausse valeur plausible (ce qui ferait de cette classe
     * un second producteur silencieux du defaut que RG-31 interdit),
     * CETTE CLASSE N'EST JAMAIS INTERROGEE SUR CES DEUX CLES : Modules\Core
     * \Services\ParametresFilialeEnBase ne les delegue PAS a $this->repli
     * (voir son code : elle rend null directement si la ligne est absente).
     * Cette methode leve donc une LogicException si elle est neanmoins
     * appelee, pour transformer tout appel futur par erreur en echec bruyant
     * plutot qu'en un seuil invente qui ouvrirait RG-31 en silence.
     */
    public function seuilValidationDevisNiveau1(int $filialeId): ?int
    {
        throw new LogicException(
            'ParametresFilialeParDefaut::seuilValidationDevisNiveau1() ne doit jamais etre appelee : '.
            'seuil_validation_devis_niveau_1 n\'a aucun defaut documente (docs/schema-donnees.md lignes 174-176). '.
            'Modules\Core\Services\ParametresFilialeEnBase rend null directement sans passer par ce repli.'
        );
    }

    /**
     * MEME CHOIX QUE seuilValidationDevisNiveau1() ci-dessus.
     */
    public function seuilValidationDevisNiveau2(int $filialeId): ?int
    {
        throw new LogicException(
            'ParametresFilialeParDefaut::seuilValidationDevisNiveau2() ne doit jamais etre appelee : '.
            'seuil_validation_devis_niveau_2 n\'a aucun defaut documente (docs/schema-donnees.md lignes 174-176). '.
            'Modules\Core\Services\ParametresFilialeEnBase rend null directement sans passer par ce repli.'
        );
    }
}
