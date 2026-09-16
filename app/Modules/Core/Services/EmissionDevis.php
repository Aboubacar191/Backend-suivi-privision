<?php

namespace Modules\Core\Services;

use Illuminate\Support\Facades\DB;
use Modules\Core\Events\DevisEmis;
use Modules\Core\Models\Devis;
use Modules\Core\Models\Utilisateur;

/**
 * ARCHI-L2 § ADR-L2-05, ADR-L2-01 point (3.c) — POST /devis/{id}/emettre.
 * RG-13 : la piste ne passe a offre_emise QUE lorsqu'un de ses devis passe a
 * emis — c'est ICI, et nulle part ailleurs, que cette transition de piste
 * est declenchee.
 */
class EmissionDevis
{
    public function __construct(
        private readonly TransitionStatutDevis $transitions,
        private readonly TransitionStatutPiste $transitionsPiste,
        private readonly PublicationEvenement $publication,
    ) {}

    public function emettre(Devis $devis, Utilisateur $auteur): Devis
    {
        $this->transitions->verifier($devis->statut, 'emis');

        $devis = DB::transaction(function () use ($devis, $auteur): Devis {
            $devis->statut = 'emis';
            $devis->date_emission ??= now()->toDateString();
            $devis->updated_by = $auteur->getKey();
            $devis->save();

            // RG-13 — la piste peut deja etre au-dela de offre_emise
            // (negociation, gagnee...) : on ne transitionne QUE si la carte
            // de Core\Services\TransitionStatutPiste l'autorise encore.
            $piste = $devis->piste;

            if ($this->transitionsPiste->estAutorisee($piste->statut, 'offre_emise')) {
                $this->transitionsPiste->passerAOffreEmise($piste, $auteur);
            }

            return $devis;
        });

        $this->publication->publier(new DevisEmis(
            devisId: $devis->getKey(),
            filialeId: $devis->filiale_id,
            pisteId: $devis->piste_id,
            montantHt: $devis->total_ht,
            devise: $devis->devise,
            emisLe: $devis->date_emission->toDateString(),
            declencheurUtilisateurId: $auteur->getKey(),
        ));

        return $devis;
    }
}
