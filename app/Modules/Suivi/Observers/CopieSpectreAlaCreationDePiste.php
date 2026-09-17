<?php

namespace Modules\Suivi\Observers;

// ARCHI-L3 § ADR-L3-04 : cet observer de suivi s'execute DANS LA TRANSACTION
// de creation d'une piste de core (Modules\Core\Models\Piste::created()).
// C'est un couplage REEL et ASSUME : un module ne peut referencer que Core
// et lui-meme (CLAUDE.md), et suivi observant un modele de core est un sens
// de dependance LEGAL (l'inverse ne le serait pas). Documente ici, cote
// suivi, plutot que dans Core\Models\Piste, pour ne pas obliger core a
// connaitre suivi.

use Modules\Core\Models\Piste;
use Modules\Core\Services\ActivationModule;
use Modules\Suivi\Models\SpectreDecision;
use Modules\Suivi\Models\SpectrePiste;

/**
 * RG-08 — copie le spectre du TIERS vers la piste A LA CREATION de celle-ci.
 * EXCEPTION ECRITE au principe de non-blocage (docs/architecture.md ligne
 * 43, qui vise les ecouteurs D'EVENEMENTS INTER-MODULES) : cet observer est
 * SYNCHRONE et son echec fait echouer la creation de la piste — RG-08 exige
 * l'ATOMICITE, aucune piste ne doit exister sans son spectre herite.
 *
 * CINQ REGLES (ADR-L3-04) :
 *  1. Conditionne par l'activation du module 'suivi' pour la filiale de la
 *     piste : module installe mais eteint -> aucune copie.
 *  2. Copie des VALEURS, jamais des references (aucune FK vers
 *     spectre_decision).
 *  3. filiale_id est CELLE DE LA PISTE, ecrite explicitement.
 *  4. IDEMPOTENTE : upsert sur les cles des index uniques partiels
 *     (piste_id, contact_id) et (piste_id, fonction_decisionnelle_id) WHERE
 *     contact_id IS NULL.
 *  5. Spectre de tiers vide -> spectre de piste vide, sans erreur (couverture
 *     null, etat normal).
 */
class CopieSpectreAlaCreationDePiste
{
    public function __construct(private readonly ActivationModule $activationModule) {}

    public function created(Piste $piste): void
    {
        if (! $this->activationModule->estActif((int) $piste->filiale_id, 'suivi')) {
            return;
        }

        $lignes = SpectreDecision::query()->where('tiers_id', $piste->tiers_id)->get();

        foreach ($lignes as $ligne) {
            $cle = $ligne->contact_id !== null
                ? ['piste_id' => $piste->getKey(), 'contact_id' => $ligne->contact_id]
                : ['piste_id' => $piste->getKey(), 'fonction_decisionnelle_id' => $ligne->fonction_decisionnelle_id, 'contact_id' => null];

            SpectrePiste::query()->updateOrCreate($cle, [
                'filiale_id' => $piste->filiale_id,
                'fonction_decisionnelle_id' => $ligne->fonction_decisionnelle_id,
                'poids' => $ligne->poids,
                'created_by' => $piste->created_by,
                'updated_by' => $piste->created_by,
            ]);
        }
    }
}
