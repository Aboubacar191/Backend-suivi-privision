<?php

namespace Modules\Core\Services;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Modules\Core\Events\DevisAccepte;
use Modules\Core\Exceptions\DonneeInvalideMetier;
use Modules\Core\Models\Devis;
use Modules\Core\Models\Utilisateur;

/**
 * ARCHI-L2 § ADR-L2-05, ADR-L2-01 point (3.d) — POST /devis/{id}/reponse.
 * accepteLe transporte core.devis.date_acceptation, la date SAISIE, jamais
 * la date de traitement (RG-P15).
 */
class ReponseDevis
{
    public function __construct(
        private readonly TransitionStatutDevis $transitions,
        private readonly PublicationEvenement $publication,
    ) {}

    public function repondre(Devis $devis, string $reponse, Utilisateur $auteur, ?string $dateAcceptation = null): Devis
    {
        $nouveauStatut = match ($reponse) {
            'accepte' => 'accepte',
            'refuse' => 'refuse',
            default => throw new DonneeInvalideMetier(
                'reponse_devis_invalide',
                "Reponse de devis invalide : {$reponse}.",
                ['reponse' => ['Valeurs autorisees : accepte, refuse.']],
            ),
        };

        $this->transitions->verifier($devis->statut, $nouveauStatut);

        $devis = DB::transaction(function () use ($devis, $nouveauStatut, $dateAcceptation, $auteur): Devis {
            $devis->statut = $nouveauStatut;

            if ($nouveauStatut === 'accepte') {
                $devis->date_acceptation = $dateAcceptation !== null ? Carbon::parse($dateAcceptation) : now();
            }

            $devis->updated_by = $auteur->getKey();
            $devis->save();

            return $devis;
        });

        if ($nouveauStatut === 'accepte') {
            $this->publication->publier(new DevisAccepte(
                devisId: $devis->getKey(),
                filialeId: $devis->filiale_id,
                pisteId: $devis->piste_id,
                montantHt: $devis->total_ht,
                devise: $devis->devise,
                accepteLe: $devis->date_acceptation->toDateString(),
                declencheurUtilisateurId: $auteur->getKey(),
            ));
        }

        return $devis;
    }
}
