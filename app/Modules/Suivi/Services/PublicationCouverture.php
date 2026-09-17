<?php

namespace Modules\Suivi\Services;

use Modules\Core\Events\SpectreMisAJour;
use Modules\Core\Services\PublicationEvenement;

/**
 * ARCHI-L3 § ADR-L3-01 — SEUL emetteur de SpectreMisAJour du projet
 * (seuils_qualite.emissions_de_SpectreMisAJour_hors_PublicationCouverture =
 * 0). Appele depuis DEUX chemins et deux seulement : Suivi\Services\
 * SpectrePiste apres tout PUT du spectre d'une piste, et Suivi\Listeners\
 * RecalculerCouvertureApresActivite sur Modules\Core\Events\ActiviteEnregistree.
 *
 * N'EMET JAMAIS si la couverture est indefinie : la charge utile declare
 * `string $couverture` non nullable, on ne peut pas transporter « indefini »
 * sans modifier une classe de core ecrite en L2 (hors perimetre).
 */
class PublicationCouverture
{
    public function __construct(
        private readonly CouvertureDecisionnelle $couverture,
        private readonly PublicationEvenement $publication,
    ) {}

    /**
     * Appeler APRES COMMIT de l'operation qui a fait bouger le spectre ou le
     * numerateur (conventions.structure_des_services_de_L2 : transaction ->
     * commit -> publication d'evenement). SpectreMisAJour implemente de
     * surcroit ShouldDispatchAfterCommit (cumul de garanties, ADR-L2-01).
     */
    public function publierPour(int $pisteId, int $filialeId, ?int $declencheurUtilisateurId = null): void
    {
        $couverture = $this->couverture->pourPiste($pisteId);

        if ($couverture === null) {
            return;
        }

        $this->publication->publier(new SpectreMisAJour(
            pisteId: $pisteId,
            filialeId: $filialeId,
            couverture: $couverture,
            calculeLe: now()->toISOString(),
            declencheurUtilisateurId: $declencheurUtilisateurId,
        ));
    }
}
