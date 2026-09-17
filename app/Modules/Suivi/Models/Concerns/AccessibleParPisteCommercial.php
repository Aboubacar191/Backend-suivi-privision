<?php

namespace Modules\Suivi\Models\Concerns;

use Modules\Core\Models\Piste;
use Modules\Core\Models\Utilisateur;

/**
 * ARCHI-L3 § ADR-L3-06 — utilise par Modules\Suivi\Models\SpectrePiste :
 * « le droit sur un spectre derive de la piste qui le porte. » Predicats du
 * MODELE (GARDE 1 — zero flot de controle — ne porte que sur les fichiers de
 * Policy, pas sur les modeles, exactement comme Modules\Core\Models\Piste::
 * estCoCommercial() et Modules\Core\Models\Activite::appartientA()).
 *
 * @property-read Piste|null $piste
 * @property-read int $filiale_id
 */
trait AccessibleParPisteCommercial
{
    public function accessibleParCommercial(Utilisateur $utilisateur): bool
    {
        return $this->piste !== null
            && ($this->piste->porteur_id === $utilisateur->getKey() || $this->piste->estCoCommercial($utilisateur));
    }

    public function releveDeLequipe(?int $equipeId): bool
    {
        return $equipeId !== null && $this->piste !== null && $this->piste->releveDeLequipe($equipeId);
    }

    public function filialeId(): int
    {
        return (int) $this->filiale_id;
    }
}
