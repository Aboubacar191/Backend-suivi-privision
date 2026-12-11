<?php

namespace Modules\Suivi\Services;

use Modules\Core\Contracts\FournisseurCouvertureDecisionnelle;
use Modules\Core\Models\Piste;
use Modules\Core\Services\ActivationModule;

/**
 * ARCHI-L3 § ADR-L3-02 — implementation REELLE de
 * Modules\Core\Contracts\FournisseurCouvertureDecisionnelle. Nom IMPOSE par
 * docs/architecture.md ligne 69. Delegue a Suivi\Services\
 * CouvertureDecisionnelle, rend NULL si le module suivi n'est pas ACTIF pour
 * la filiale de la piste (l'activation commerciale d'un module ne cree pas
 * une capacite qu'il n'a pas payee) — ou si la piste n'est pas visible dans
 * le contexte courant (Global Scope de core_piste).
 */
class SpectreDecisionProvider implements FournisseurCouvertureDecisionnelle
{
    public function __construct(
        private readonly CouvertureDecisionnelle $couverture,
        private readonly ActivationModule $activationModule,
    ) {}

    public function pourPiste(int $pisteId): ?string
    {
        $filialeId = Piste::query()->whereKey($pisteId)->value('filiale_id');

        if ($filialeId === null || ! $this->activationModule->estActif((int) $filialeId, 'suivi')) {
            return null;
        }

        return $this->couverture->pourPiste($pisteId);
    }
}
