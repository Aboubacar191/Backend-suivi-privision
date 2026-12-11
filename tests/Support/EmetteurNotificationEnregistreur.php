<?php

namespace Tests\Support;

use Modules\Core\Contracts\EmetteurNotification;
use Modules\Core\Services\DemandeNotification;

/**
 * ARCHI-L7 § ADR-L7-08 — SOUS Illuminate\Foundation\Testing\RefreshDatabase,
 * la transaction de test ne se referme JAMAIS (rollback seulement) : un
 * callback DB::afterCommit enregistre par Modules\Core\Services\
 * EmissionNotification::emettre() pendant un test NE S'EXECUTE DONC JAMAIS
 * dans ce test (fait du framework, verifie et documente par
 * tests/Feature/Core/Services/EmissionNotificationTest.php). PROUVER LE
 * CABLAGE D'UN APPELANT (« au bon moment, avec le bon destinataire, sur le
 * bon type ») exige donc de substituer l'IMPLEMENTATION de l'interface,
 * jamais la table core_notification elle-meme.
 *
 * CE DOUBLE CAPTURE LES DemandeNotification RECUES, SANS RIEN PERSISTER : il
 * prouve que l'appelant (Suivi\Services\CircuitValidationDevis,
 * Modules\Pilotage\Jobs\CalculerSuiviPeriode) invoque REELLEMENT le contrat
 * au bon moment du circuit metier, avec le bon type, la bonne filiale et les
 * bons destinataires DEJA RESOLUS depuis des donnees REELLES de la base
 * (Core\Services\ResolutionDestinataires). La persistance elle-meme
 * (insertion groupee, canal, cycle de vie) est prouvee INDEPENDAMMENT et
 * inconditionnellement par EmissionNotificationTest, qui n'est concerne par
 * AUCUN appelant particulier.
 */
final class EmetteurNotificationEnregistreur implements EmetteurNotification
{
    /** @var list<DemandeNotification> */
    public array $recues = [];

    public function emettre(DemandeNotification $demande): void
    {
        $this->recues[] = $demande;
    }

    /**
     * @return list<DemandeNotification>
     */
    public function recuesDeType(string $type): array
    {
        return array_values(array_filter($this->recues, static fn (DemandeNotification $d): bool => $d->type === $type));
    }
}
