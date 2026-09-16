<?php

namespace Modules\Core\Services;

use Illuminate\Support\Facades\DB;
use Modules\Core\Exceptions\ConflitDonnees;
use Modules\Core\Models\HistoriqueStatutTiers;
use Modules\Core\Models\Tiers;
use Modules\Core\Models\Utilisateur;

/**
 * ARCHI-L2 § ADR-L2-04 point (4) — carte UNIQUE des transitions autorisees de
 * core.tiers.statut. IRREVERSIBILITE de la conversion (RG-25) : client ->
 * prospect et ancien_client -> prospect sont ABSENTES de la carte et donc
 * refusees. Portee par CE SERVICE et un test, PAS par un CHECK ni un
 * declencheur : un CHECK ne voit pas l'ancienne valeur d'une ligne, et le
 * projet n'utilise aucun trigger (ADR-L2-04, consequences_acceptees).
 */
class TransitionStatutTiers
{
    /**
     * @var array<string, list<string>>
     */
    private const TRANSITIONS = [
        'prospect' => ['client', 'archive'],
        // ancien_client -> client : une reprise de relation n'est PAS une
        // deconversion (ADR-L2-04 point 4).
        'client' => ['ancien_client', 'archive'],
        'ancien_client' => ['client', 'archive'],
        'archive' => [],
    ];

    public function estAutorisee(string $ancienStatut, string $nouveauStatut): bool
    {
        return in_array($nouveauStatut, self::TRANSITIONS[$ancienStatut] ?? [], true);
    }

    /**
     * RG-25 — leve 409 'transition_statut_interdite' si la transition ne
     * figure pas dans la carte (client -> prospect, notamment).
     */
    public function verifier(string $ancienStatut, string $nouveauStatut): void
    {
        if (! $this->estAutorisee($ancienStatut, $nouveauStatut)) {
            throw new ConflitDonnees(
                'transition_statut_interdite',
                "Transition de statut {$ancienStatut} -> {$nouveauStatut} interdite (RG-25)."
            );
        }
    }

    /**
     * RG-22, ADR-L2-06 — sortie par statut='archive', jamais de suppression
     * physique. Ecrit l'entite ET sa ligne d'historique dans LA MEME
     * transaction (conventions.transactions_et_evenements). Aucun evenement
     * core n'est publie ici : ADR-L2-01 n'en prevoit aucun pour tiers.statut.
     */
    public function archiver(Tiers $tiers, string $motif, Utilisateur $auteur): Tiers
    {
        $this->verifier($tiers->statut, 'archive');

        return DB::transaction(function () use ($tiers, $motif, $auteur): Tiers {
            $ancienStatut = $tiers->statut;

            $tiers->statut = 'archive';
            $tiers->updated_by = $auteur->getKey();
            $tiers->save();

            HistoriqueStatutTiers::query()->create([
                'filiale_id' => $tiers->filiale_id,
                'tiers_id' => $tiers->getKey(),
                'ancien_statut' => $ancienStatut,
                'nouveau_statut' => 'archive',
                'motif' => $motif,
                'date' => now(),
                'valide_par' => $auteur->getKey(),
                'created_by' => $auteur->getKey(),
                'updated_by' => $auteur->getKey(),
            ]);

            return $tiers;
        });
    }
}
