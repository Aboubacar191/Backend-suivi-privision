<?php

namespace Modules\Suivi\Services;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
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
     * ARB-L3-02 — meme patron que Modules\Suivi\Services\AffectationCompte::
     * creerUneLigne (lignes 142-151) : l'index unique partiel EN BASE reste
     * le filet de dernier recours (deux demandes concurrentes), le try/catch
     * traduit sa violation en 409 exploitable au lieu d'un 500.
     */
    private const CONTRAINTE_DEMANDE_EN_ATTENTE_UNIQUE = 'uq_demande_attribution_en_attente';

    /**
     * EF-5.7, RG-29 — 'type' vaut 'attribution_compte' (role_demande NULL)
     * ou 'ouverture_piste' (role_demande OBLIGATOIRE), CHECK deja porte en
     * base par la migration de suivi_demande_attribution.
     *
     * ARB-L3-02 — l'index unique partiel uq_demande_attribution_en_attente
     * (tiers_id, demandeur_id, type) WHERE statut = 'en_attente' EXISTE en
     * base ; sans ce try/catch, une seconde demande identique (ou deux
     * demandes concurrentes) rendait un 500 au lieu du 409
     * 'demande_en_attente_existante' publie par le contrat.
     *
     * DB::transaction() ENVELOPPE le create(), MEME PATRON que
     * AffectationCompte::affecter() autour de creerUneLigne : sous
     * PostgreSQL, une violation de contrainte met la transaction COURANTE en
     * echec pour toute commande suivante tant qu'elle n'est pas annulee. Sans
     * cette enveloppe (donc sans SAVEPOINT emis par Laravel), le catch
     * intercepterait bien l'exception mais laisserait la transaction ouverte
     * (celle du test, ou celle d'un appelant HTTP) inutilisable pour la
     * moindre requete suivante.
     */
    public function demander(Tiers $tiers, Utilisateur $demandeur, string $type, ?string $roleDemande, string $justification): DemandeAttributionModele
    {
        try {
            return DB::transaction(fn (): DemandeAttributionModele => DemandeAttributionModele::query()->create([
                'filiale_id' => $tiers->filiale_id,
                'tiers_id' => $tiers->getKey(),
                'demandeur_id' => $demandeur->getKey(),
                'type' => $type,
                'role_demande' => $roleDemande,
                'justification' => $justification,
                'statut' => 'en_attente',
                'created_by' => $demandeur->getKey(),
                'updated_by' => $demandeur->getKey(),
            ]));
        } catch (QueryException $exception) {
            if ($this->estViolationDemandeEnAttenteUnique($exception)) {
                throw new ConflitDonnees(
                    'demande_en_attente_existante',
                    'Une demande en attente existe deja pour ce tiers, ce demandeur et ce type (RG-29).'
                );
            }

            throw $exception;
        }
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

    private function estViolationDemandeEnAttenteUnique(QueryException $exception): bool
    {
        return in_array((string) ($exception->errorInfo[0] ?? $exception->getCode()), ['23505', '23000'], true)
            && str_contains($exception->getMessage(), self::CONTRAINTE_DEMANDE_EN_ATTENTE_UNIQUE);
    }
}
