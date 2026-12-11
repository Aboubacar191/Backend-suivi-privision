<?php

namespace Modules\Core\Services;

use Illuminate\Support\Facades\DB;
use Modules\Core\Exceptions\ConflitDonnees;
use Modules\Core\Models\HistoriqueStatutTiers;
use Modules\Core\Models\Tiers;
use Modules\Core\Models\Utilisateur;

/**
 * ARCHI-L2 § ADR-L2-04 point (4) — carte UNIQUE des transitions autorisees de
 * core_tiers.statut. IRREVERSIBILITE de la conversion (RG-25) : client ->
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

    /**
     * RG-26, EF-4.6, premier volet, AUTOMATIQUE — un client sans piste
     * gagnee depuis le delai parametre par filiale
     * (Core\Contracts\ResolveurParametreFiliale::delaiClientAncienMois())
     * passe au statut Ancien client. Orchestre par Core\Services\
     * DormanceClient, appele par la tache planifiee
     * core:basculer-ancien-client.
     *
     * AUCUN utilisateur authentifie en contexte console : created_by et
     * updated_by restent NULL (meme convention que Core\Services\
     * PurgeNotifications). valide_par reste NULL lui aussi — aucun acteur
     * humain n'a « valide » cette bascule — mais CE N'EST PAS une demande de
     * conversion en attente au sens d'ADR-L2-04 (ce sens-la est reserve a
     * nouveau_statut = 'client') : scopeValides() et TiersDetailleResource
     * ont ete ajustes pour ne cacher que cette demande-la, pas cette ligne.
     * AUCUN evenement core : les six d'ADR-L2-01 ne portent pas cette
     * transition.
     */
    public function basculerAncienClient(Tiers $tiers): Tiers
    {
        $this->verifier($tiers->statut, 'ancien_client');

        return DB::transaction(function () use ($tiers): Tiers {
            $ancienStatut = $tiers->statut;

            $tiers->statut = 'ancien_client';
            $tiers->save();

            HistoriqueStatutTiers::query()->create([
                'filiale_id' => $tiers->filiale_id,
                'tiers_id' => $tiers->getKey(),
                'ancien_statut' => $ancienStatut,
                'nouveau_statut' => 'ancien_client',
                'motif' => 'Bascule automatique (RG-26) : aucune piste gagnee depuis le delai parametre.',
                'date' => now(),
                'valide_par' => null,
                'created_by' => null,
                'updated_by' => null,
            ]);

            return $tiers;
        });
    }

    /**
     * RG-26, EF-4.6, second volet — une piste gagnee sur un tiers
     * actuellement Ancien client le reactive en Client. Appele UNIQUEMENT
     * par Core\Services\TransitionStatutPiste::marquerGagnee() (point
     * d'entree unique du statut 'gagnee' de core_piste) : pas une tache
     * planifiee, mais le pendant OBLIGATOIRE de basculerAncienClient() sans
     * lequel RG-26 laisserait un client definitivement bloque en Ancien
     * client apres avoir regagne une affaire.
     *
     * Ne fait rien (rend null) si le tiers n'est pas Ancien client : ce
     * n'est PAS une reconversion au sens de RG-25 (prospect -> client reste
     * le seul chemin de Core\Services\ConversionTiers). Un utilisateur reel
     * declenche toujours cet appel (celui qui marque la piste gagnee) :
     * valide_par est donc renseigne, contrairement a basculerAncienClient().
     */
    public function reactiverClient(Tiers $tiers, Utilisateur $auteur): ?Tiers
    {
        if ($tiers->statut !== 'ancien_client') {
            return null;
        }

        $this->verifier('ancien_client', 'client');

        return DB::transaction(function () use ($tiers, $auteur): Tiers {
            $tiers->statut = 'client';
            $tiers->updated_by = $auteur->getKey();
            $tiers->save();

            HistoriqueStatutTiers::query()->create([
                'filiale_id' => $tiers->filiale_id,
                'tiers_id' => $tiers->getKey(),
                'ancien_statut' => 'ancien_client',
                'nouveau_statut' => 'client',
                'motif' => 'Reactivation automatique (RG-26) : nouvelle piste gagnee.',
                'date' => now(),
                'valide_par' => $auteur->getKey(),
                'created_by' => $auteur->getKey(),
                'updated_by' => $auteur->getKey(),
            ]);

            return $tiers;
        });
    }
}
