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

    /**
     * RG-31 — retourne les deux seuils, en FCFA entiers (regle 6 de
     * CLAUDE.md). Les valeurs de core.parametre_filiale sont contraintes en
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
                "La filiale #{$filialeId} n'a pas les deux seuils de validation de devis configures (RG-31)."
            );
        }

        $niveau1 = (int) $lignes->get(self::CLE_NIVEAU_1);
        $niveau2 = (int) $lignes->get(self::CLE_NIVEAU_2);

        if ($niveau2 <= $niveau1) {
            throw new ConflitDonnees(
                'seuils_validation_incoherents',
                "La filiale #{$filialeId} a un seuil de niveau 2 ({$niveau2}) inferieur ou egal au seuil de niveau 1 ({$niveau1})."
            );
        }

        return ['niveau_1' => $niveau1, 'niveau_2' => $niveau2];
    }
}
