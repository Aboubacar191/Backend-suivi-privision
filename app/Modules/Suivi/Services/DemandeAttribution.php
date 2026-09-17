<?php

namespace Modules\Suivi\Services;

use Modules\Core\Exceptions\ConflitDonnees;
use Modules\Core\Exceptions\RefusMetier;
use Modules\Core\Models\Tiers;
use Modules\Core\Models\Utilisateur;
use Modules\Suivi\Models\DemandeAttribution as DemandeAttributionModele;

/**
 * ARCHI-L3 § conventions.structure_des_services_de_L3 — EF-5.7, RG-29.
 *
 * L'APPROBATION N'AUTORISE PAS elle-meme la creation de l'affectation de
 * compte ou de la piste : cet acte reste explicite, trace separement
 * (schema-donnees.md lignes 488-489). Un service qui creerait l'affectation
 * dans la foulee de l'approbation rendrait RG-27 dependant d'un chemin
 * cache.
 */
class DemandeAttribution
{
    /**
     * EF-5.7, RG-29 — 'type' vaut 'attribution_compte' (role_demande NULL)
     * ou 'ouverture_piste' (role_demande OBLIGATOIRE), CHECK deja porte en
     * base par la migration de suivi.demande_attribution.
     */
    public function demander(Tiers $tiers, Utilisateur $demandeur, string $type, ?string $roleDemande, string $justification): DemandeAttributionModele
    {
        return DemandeAttributionModele::query()->create([
            'filiale_id' => $tiers->filiale_id,
            'tiers_id' => $tiers->getKey(),
            'demandeur_id' => $demandeur->getKey(),
            'type' => $type,
            'role_demande' => $roleDemande,
            'justification' => $justification,
            'statut' => 'en_attente',
            'created_by' => $demandeur->getKey(),
            'updated_by' => $demandeur->getKey(),
        ]);
    }

    public function approuver(DemandeAttributionModele $demande, Utilisateur $decideur, ?string $motif = null): DemandeAttributionModele
    {
        $this->decider($demande, $decideur, 'approuvee', $motif);

        return $demande;
    }

    public function refuser(DemandeAttributionModele $demande, Utilisateur $decideur, ?string $motif = null): DemandeAttributionModele
    {
        $this->decider($demande, $decideur, 'refusee', $motif);

        return $demande;
    }

    /**
     * « Un demandeur ne decide jamais de sa propre demande » — meme
     * principe que « un valideur ne valide pas son propre devis »
     * (docs/securite-droits.md ligne 119). ADR-L3-06 : cette verification vit
     * ICI (dans le SERVICE), pas dans la Policy — elle depend de l'ETAT de
     * l'objet (decideur_id), pas du role.
     */
    private function decider(DemandeAttributionModele $demande, Utilisateur $decideur, string $statut, ?string $motif): void
    {
        if ($demande->demandeur_id === $decideur->getKey()) {
            throw new RefusMetier('decideur_est_le_demandeur', 'Un demandeur ne peut pas decider de sa propre demande.');
        }

        if ($demande->statut !== 'en_attente') {
            throw new ConflitDonnees('demande_deja_decidee', 'Cette demande a deja ete decidee.');
        }

        $demande->statut = $statut;
        $demande->decideur_id = $decideur->getKey();
        $demande->motif_decision = $motif;
        $demande->decide_at = now();
        $demande->updated_by = $decideur->getKey();
        $demande->save();
    }
}
