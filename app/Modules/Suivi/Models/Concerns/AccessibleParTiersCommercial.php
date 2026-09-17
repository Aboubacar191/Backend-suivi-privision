<?php

namespace Modules\Suivi\Models\Concerns;

use Modules\Core\Models\Piste;
use Modules\Core\Models\Utilisateur;
use Modules\Suivi\Models\AffectationCompte;

/**
 * ARCHI-L3 § ADR-L3-06 — utilise par Modules\Suivi\Models\SpectreDecision et
 * Modules\Suivi\Models\SolutionExistante (« SolutionExistantePolicy suit le
 * regime de SpectrePolicy sur le tiers ») : « la branche 'commercial'
 * s'appuie sur la detention du compte (suivi.affectation_compte active,
 * RG-27) OU sur le fait de porter une piste active chez ce tiers — RG-29
 * prevoit explicitement qu'on travaille une piste sans detenir le compte, et
 * refuser le spectre dans ce cas rendrait la piste inconduisible. »
 *
 * Predicats du MODELE : GARDE 1 (zero flot de controle) ne porte que sur les
 * fichiers de Policy, pas sur les modeles.
 *
 * @property-read int $tiers_id
 * @property-read int $filiale_id
 */
trait AccessibleParTiersCommercial
{
    public function accessibleParCommercial(Utilisateur $utilisateur): bool
    {
        $detientLeCompte = AffectationCompte::query()
            ->actives()
            ->where('tiers_id', $this->tiers_id)
            ->where('commercial_id', $utilisateur->getKey())
            ->exists();

        if ($detientLeCompte) {
            return true;
        }

        return Piste::query()
            ->where('tiers_id', $this->tiers_id)
            ->where('archive', false)
            ->get()
            ->contains(fn (Piste $piste): bool => $piste->porteur_id === $utilisateur->getKey() || $piste->estCoCommercial($utilisateur));
    }

    public function releveDeLequipe(?int $equipeId): bool
    {
        if ($equipeId === null) {
            return false;
        }

        $detenteurDeLequipe = AffectationCompte::query()
            ->actives()
            ->where('tiers_id', $this->tiers_id)
            ->whereHas('commercial', fn ($requete) => $requete->where('equipe_id', $equipeId))
            ->exists();

        if ($detenteurDeLequipe) {
            return true;
        }

        return Piste::query()
            ->where('tiers_id', $this->tiers_id)
            ->where('archive', false)
            ->get()
            ->contains(fn (Piste $piste): bool => $piste->releveDeLequipe($equipeId));
    }

    public function filialeId(): int
    {
        return (int) $this->filiale_id;
    }
}
