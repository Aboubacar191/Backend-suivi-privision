<?php

namespace Modules\Core\Services;

use Modules\Core\Exceptions\ConflitDonnees;

/**
 * ARCHI-L2 § ADR-L2-05 point (4) — carte COMPLETE des transitions de
 * core_devis.statut, ECRITE EN ENTIER DES L2 : brouillon -> en_validation ->
 * valide -> emis -> (accepte|refuse|expire) ; brouillon -> emis (chemin
 * direct, mode autonome Pilocom) ; valide|emis -> remplace (versionnement).
 * En L2 seules brouillon->emis, emis->accepte|refuse sont DECLENCHABLES
 * (aucun appelant pour 'en_validation'/'valide'/'remplace' : L4 les
 * apportera, PAS la carte — ecrire la carte en entier des maintenant evite
 * qu'elle soit reecrite en deux exemplaires, ADR-L1-12).
 */
class TransitionStatutDevis
{
    /**
     * @var array<string, list<string>>
     */
    private const TRANSITIONS = [
        'brouillon' => ['en_validation', 'emis'],
        'en_validation' => ['valide'],
        'valide' => ['emis', 'remplace'],
        'emis' => ['accepte', 'refuse', 'expire', 'remplace'],
        'accepte' => [],
        'refuse' => [],
        'expire' => [],
        'remplace' => [],
    ];

    public function estAutorisee(string $ancienStatut, string $nouveauStatut): bool
    {
        return in_array($nouveauStatut, self::TRANSITIONS[$ancienStatut] ?? [], true);
    }

    public function verifier(string $ancienStatut, string $nouveauStatut): void
    {
        if (! $this->estAutorisee($ancienStatut, $nouveauStatut)) {
            throw new ConflitDonnees(
                'transition_statut_interdite',
                "Transition de statut devis {$ancienStatut} -> {$nouveauStatut} interdite."
            );
        }
    }
}
