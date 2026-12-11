<?php

namespace Modules\Core\Http\Controllers;

use Modules\Core\Http\Requests\EcritureFonctionDecisionnellePartielleRequest;
use Modules\Core\Http\Requests\EcritureFonctionDecisionnelleRequest;
use Modules\Core\Http\Requests\OrdreFonctionsDecisionnellesRequest;
use Modules\Core\Models\FonctionDecisionnelle;

/**
 * API-L1 /referentiels/fonctions-decisionnelles — EF-2.2. ADR-L1-06.
 *
 * Second (et dernier, avec TypeActivite) des cinq referentiels a utiliser
 * des FormRequest dediees (demande directe, hors maquette : colonne « Code »
 * de l'ecran 91) plutot que les classes communes.
 */
class FonctionDecisionnelleController extends ReferentielControllerAbstrait
{
    protected function modele(): string
    {
        return FonctionDecisionnelle::class;
    }

    protected function codeConflit(): string
    {
        return 'EF-2.2';
    }

    /**
     * Demande directe (hors maquette) — migration 2026_10_09_000055 : en plus
     * de uq_fonction_decisionnelle_filiale_libelle (seule contrainte des
     * quatre autres referentiels), cette table porte desormais
     * uq_fonction_decisionnelle_filiale_code. TraduitConflitsBaseDeDonnees
     * traduit TOUTE violation d'unicite (23505) en 409 ; sans cette
     * correspondance, un doublon de CODE recevrait le message « Ce libelle
     * est deja utilise... », qui serait faux puisque le libelle n'est pour
     * rien dans ce conflit-la.
     *
     * @return array<string, array{string, string}>
     */
    protected function correspondancesConflitSupplementaires(): array
    {
        return [
            'uq_fonction_decisionnelle_filiale_code' => ['EF-2.2', 'Ce code est deja utilise dans cette filiale.'],
        ];
    }

    protected function requeteCreation(): string
    {
        return EcritureFonctionDecisionnelleRequest::class;
    }

    protected function requeteModification(): string
    {
        return EcritureFonctionDecisionnellePartielleRequest::class;
    }

    protected function requeteOrdre(): string
    {
        return OrdreFonctionsDecisionnellesRequest::class;
    }
}
