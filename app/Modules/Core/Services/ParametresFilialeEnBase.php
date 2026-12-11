<?php

namespace Modules\Core\Services;

use Modules\Core\Contracts\ResolveurParametreFiliale;
use Modules\Core\Exceptions\DonneeInvalideMetier;
use Modules\Core\Models\ParametreFiliale;
use Modules\Core\Services\Repli\ParametresFilialeParDefaut;

/**
 * ADR-L6-08, BUG-L6-01 (clot BUG-L5-03) — IMPLEMENTATION REELLE de
 * Modules\Core\Contracts\ResolveurParametreFiliale : lit core_parametre_filiale
 * (migree depuis L4, docs/schema-donnees.md lignes 123-178). EXACTEMENT UNE
 * classe lit cette table pour le compte du contrat
 * (seuils_qualite.implementations_reelles_du_resolveur_de_parametres).
 *
 * REGLE DE LECTURE IMPOSEE : les treize cles sont a liste blanche en base
 * (chk_parametre_filiale_cle) ; une ligne ABSENTE retombe sur le DEFAUT
 * COMPOSE (Modules\Core\Services\Repli\ParametresFilialeParDefaut) ; une
 * ligne PRESENTE mais de valeur illisible est une ERREUR, jamais un defaut
 * silencieux.
 *
 * MISE EN CACHE : memoisation DANS L'INSTANCE, pour la duree de la requete
 * uniquement — cette classe est liee en SINGLETON
 * (Modules\Core\CoreServiceProvider::register()), jamais dans Redis.
 *
 * Les deux seuils (EF-P6.8, EF-P7.7) rendent une CHAINE DECIMALE brute, telle
 * que stockee ('10' signifie DIX POUR CENT) : la conversion en dix-milliemes
 * vit dans Pilotage\Services\CalculCascade, pas ici (standards.
 * taux_parts_et_poids). Le CAST est 'string', jamais 'float' ni 'double'.
 */
final class ParametresFilialeEnBase implements ResolveurParametreFiliale
{
    /** @var array<string, string|null> */
    private array $cache = [];

    public function __construct(private readonly ParametresFilialeParDefaut $repli) {}

    public function delaiModificationActiviteHeures(int $filialeId): int
    {
        $valeur = $this->lire($filialeId, 'delai_modification_activite_heures');

        return $valeur === null
            ? $this->repli->delaiModificationActiviteHeures($filialeId)
            : $this->lireEntier('delai_modification_activite_heures', $valeur);
    }

    public function validationConversionActive(int $filialeId): bool
    {
        $valeur = $this->lire($filialeId, 'validation_conversion_active');

        return $valeur === null
            ? $this->repli->validationConversionActive($filialeId)
            : $this->lireBooleen('validation_conversion_active', $valeur);
    }

    public function delaiCompteNonTravailleJours(int $filialeId): int
    {
        $valeur = $this->lire($filialeId, 'delai_compte_non_travaille_jours');

        return $valeur === null
            ? $this->repli->delaiCompteNonTravailleJours($filialeId)
            : $this->lireEntier('delai_compte_non_travaille_jours', $valeur);
    }

    /**
     * RG-P13, EF-P5.9 — deja consomme par Pilotage\Services\ValeurPiste
     * depuis L5 : c'est le parametre dont l'inertie (BUG-L6-01) rendait des
     * valeurs plausibles sans jamais lire la ligne de la filiale.
     */
    public function dureeComptabilisationMois(int $filialeId): int
    {
        $valeur = $this->lire($filialeId, 'duree_comptabilisation_mois');

        return $valeur === null
            ? $this->repli->dureeComptabilisationMois($filialeId)
            : $this->lireEntier('duree_comptabilisation_mois', $valeur);
    }

    public function seuilEcartHypothesePct(int $filialeId): string
    {
        return $this->lire($filialeId, 'seuil_ecart_hypothese_pct')
            ?? $this->repli->seuilEcartHypothesePct($filialeId);
    }

    public function seuilEcartAlertePct(int $filialeId): string
    {
        return $this->lire($filialeId, 'seuil_ecart_alerte_pct')
            ?? $this->repli->seuilEcartAlertePct($filialeId);
    }

    public function delaiScorePerimeJours(int $filialeId): int
    {
        $valeur = $this->lire($filialeId, 'delai_score_perime_jours');

        return $valeur === null
            ? $this->repli->delaiScorePerimeJours($filialeId)
            : $this->lireEntier('delai_score_perime_jours', $valeur);
    }

    /**
     * RG-17, EF-13.4 — L7d.
     */
    public function delaiPisteDormanteJours(int $filialeId): int
    {
        $valeur = $this->lire($filialeId, 'delai_piste_dormante_jours');

        return $valeur === null
            ? $this->repli->delaiPisteDormanteJours($filialeId)
            : $this->lireEntier('delai_piste_dormante_jours', $valeur);
    }

    /**
     * EF-2.6, EF-13.2 — L7d.
     */
    public function delaiRelanceAvantEcheanceJours(int $filialeId): int
    {
        $valeur = $this->lire($filialeId, 'delai_relance_avant_echeance_jours');

        return $valeur === null
            ? $this->repli->delaiRelanceAvantEcheanceJours($filialeId)
            : $this->lireEntier('delai_relance_avant_echeance_jours', $valeur);
    }

    /**
     * Mission dev-backend (ecrans 95/96/97) — RG-26, EF-4.6.
     */
    public function delaiClientAncienMois(int $filialeId): int
    {
        $valeur = $this->lire($filialeId, 'delai_client_ancien_mois');

        return $valeur === null
            ? $this->repli->delaiClientAncienMois($filialeId)
            : $this->lireEntier('delai_client_ancien_mois', $valeur);
    }

    /**
     * EF-11.2 — meme cle que Modules\Suivi\Services\ParametreFiliale::
     * lignesLibresAutorisees(), exposee ici pour le contrat generique.
     */
    public function lignesLibresAutorisees(int $filialeId): bool
    {
        $valeur = $this->lire($filialeId, 'lignes_libres_autorisees');

        return $valeur === null
            ? $this->repli->lignesLibresAutorisees($filialeId)
            : $this->lireBooleen('lignes_libres_autorisees', $valeur);
    }

    /**
     * RG-31, EF-11.7 — AUCUNE BRANCHE DE DEFAUT : rend directement null si
     * la ligne est absente, SANS appeler $this->repli (docs/schema-donnees.md
     * lignes 174-176 ; voir ParametresFilialeParDefaut pour le choix retenu
     * sur ce point precis de l'interface).
     */
    public function seuilValidationDevisNiveau1(int $filialeId): ?int
    {
        $valeur = $this->lire($filialeId, 'seuil_validation_devis_niveau_1');

        return $valeur === null ? null : $this->lireEntier('seuil_validation_devis_niveau_1', $valeur);
    }

    /**
     * RG-31, EF-11.7 — meme regle que seuilValidationDevisNiveau1().
     */
    public function seuilValidationDevisNiveau2(int $filialeId): ?int
    {
        $valeur = $this->lire($filialeId, 'seuil_validation_devis_niveau_2');

        return $valeur === null ? null : $this->lireEntier('seuil_validation_devis_niveau_2', $valeur);
    }

    /**
     * Lecture unique par (filiale, cle), memoisee POUR LA DUREE DE LA
     * REQUETE (ADR-L6-08). Retourne la valeur textuelle brute telle que
     * stockee, ou null si aucune ligne n'existe pour cette filiale et cette
     * cle.
     */
    private function lire(int $filialeId, string $cle): ?string
    {
        $clefCache = $filialeId.':'.$cle;

        if (array_key_exists($clefCache, $this->cache)) {
            return $this->cache[$clefCache];
        }

        return $this->cache[$clefCache] = ParametreFiliale::query()
            ->where('filiale_id', $filialeId)
            ->where('cle', $cle)
            ->value('valeur');
    }

    private function lireEntier(string $cle, string $valeur): int
    {
        if (preg_match('/^[0-9]+$/', $valeur) !== 1) {
            throw new DonneeInvalideMetier(
                'parametre_filiale_valeur_illisible',
                "Le parametre '{$cle}' porte une valeur illisible en base : '{$valeur}'."
            );
        }

        return (int) $valeur;
    }

    private function lireBooleen(string $cle, string $valeur): bool
    {
        if (! in_array($valeur, ['0', '1'], true)) {
            throw new DonneeInvalideMetier(
                'parametre_filiale_valeur_illisible',
                "Le parametre '{$cle}' porte une valeur illisible en base : '{$valeur}'."
            );
        }

        return $valeur === '1';
    }
}
