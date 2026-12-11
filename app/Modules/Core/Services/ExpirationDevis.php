<?php

namespace Modules\Core\Services;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Modules\Core\Models\Devis;

/**
 * RG-15, EF-11.13 — un devis au statut Emis dont la date de validite est
 * depassee passe automatiquement au statut Expire. Carte des transitions
 * (ARCHI-L2 § modele_donnees, point 4) : emis -> expire est deja ECRITE EN
 * ENTIER depuis L2 dans Core\Services\TransitionStatutDevis, seul manquait
 * l'APPELANT ('date_validite depassee').
 *
 * Tache planifiee (Core\Console\Commands\ExpirerDevis). AUCUN utilisateur
 * authentifie en contexte console : updated_by reste NULL, meme convention
 * que Modules\Core\Models\Concerns\AppartientAFiliale (« l'appelant systeme
 * ne devine rien »). AUCUN evenement core n'est publie : les six evenements
 * fixes par ADR-L2-01 ne portent pas cette transition (DevisEmis part a
 * l'emission, DevisAccepte a la reponse 'accepte', aucun des deux ici).
 */
final class ExpirationDevis
{
    public function __construct(private readonly TransitionStatutDevis $transitions) {}

    /**
     * Parcourt tous les devis Emis dont la date de validite est depassee a
     * la date de reference, et les fait passer a Expire. TOUTES LES
     * FILIALES : sans utilisateur authentifie, le Global Scope de filiale
     * ne filtre rien (comportement voulu, meme mecanisme que
     * Core\Services\PurgeNotifications) et RG-15 ne distingue pas les
     * filiales entre elles.
     */
    public function expirerTousLesEligibles(Carbon $reference): int
    {
        $debut = microtime(true);
        $compte = 0;

        Devis::query()
            ->where('statut', 'emis')
            ->whereNotNull('date_validite')
            ->whereDate('date_validite', '<', $reference->toDateString())
            ->each(function (Devis $devis) use (&$compte): void {
                if (! $this->transitions->estAutorisee($devis->statut, 'expire')) {
                    return;
                }

                $devis->statut = 'expire';
                $devis->save();
                $compte++;
            });

        $dureeMs = (int) ((microtime(true) - $debut) * 1000);

        Log::info('core_devis.expiration_automatique', [
            'volume_expire' => $compte,
            'reference' => $reference->toDateString(),
            'duree_ms' => $dureeMs,
        ]);

        return $compte;
    }
}
