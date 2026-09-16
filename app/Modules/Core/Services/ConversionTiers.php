<?php

namespace Modules\Core\Services;

use Illuminate\Support\Facades\DB;
use Modules\Core\Contracts\ResolveurParametreFiliale;
use Modules\Core\Exceptions\ConflitDonnees;
use Modules\Core\Exceptions\DonneeInvalideMetier;
use Modules\Core\Models\Contact;
use Modules\Core\Models\HistoriqueStatutTiers;
use Modules\Core\Models\Tiers;
use Modules\Core\Models\Utilisateur;

/**
 * ARCHI-L2 § ADR-L2-04 (AMB-L2-03) — RG-25, EF-4.2, EF-4.3. La DEMANDE de
 * conversion prospect -> client EST une ligne core.historique_statut_tiers a
 * valide_par NULL ; tiers.statut ne bascule qu'a la validation. Deux
 * methodes, demander() et valider() : AUCUNE autre logique de conversion
 * dans un controleur.
 */
class ConversionTiers
{
    public function __construct(
        private readonly TransitionStatutTiers $transitions,
        private readonly ResolveurParametreFiliale $parametres,
    ) {}

    /**
     * POST /tiers/{id}/convertir — dans UNE transaction. Les cinq colonnes
     * de facturation sont EXIGEES ici (jamais par un CHECK de table,
     * ADR-L2-04 point 7 : l'import initial les ignore legitimement).
     *
     * @param  array{rccm: string, compte_contribuable: string, adresse_facturation: string, contact_facturation_id: int, conditions_paiement: string}  $donneesFacturation
     */
    public function demander(
        Tiers $tiers,
        array $donneesFacturation,
        Utilisateur $auteur,
        ?int $pisteId = null,
        ?int $devisId = null,
    ): HistoriqueStatutTiers {
        // RG-25 — on ne convertit ni un client, ni un ancien client, ni un
        // tiers archive : seule prospect -> client est une DEMANDE valide.
        $this->transitions->verifier($tiers->statut, 'client');

        // ADR-L2-04 point (2) — fenetre TOCTOU : le contact de facturation
        // doit appartenir AU MEME tiers, reverifie ICI malgre le controle
        // deja porte par la FormRequest (mission separee).
        $this->verifierContactAppartientAuTiers($tiers, $donneesFacturation['contact_facturation_id']);

        return DB::transaction(function () use ($tiers, $donneesFacturation, $auteur, $pisteId, $devisId): HistoriqueStatutTiers {
            $this->verifierAucuneDemandeEnAttente($tiers);

            $validationActive = $this->parametres->validationConversionActive($tiers->filiale_id);

            $this->enregistrerFacturationEtStatut($tiers, $donneesFacturation, $auteur, $pisteId, $devisId, $validationActive);

            return HistoriqueStatutTiers::query()->create([
                'filiale_id' => $tiers->filiale_id,
                'tiers_id' => $tiers->getKey(),
                'ancien_statut' => 'prospect',
                'nouveau_statut' => 'client',
                'date' => now(),
                'piste_id' => $pisteId,
                'devis_id' => $devisId,
                'valide_par' => $validationActive ? null : $auteur->getKey(),
                'created_by' => $auteur->getKey(),
                'updated_by' => $auteur->getKey(),
            ]);
        });
    }

    /**
     * cas limite SPEC-L2 « deux conversions simultanees sur le meme tiers » —
     * une demande DEJA en attente refuse une seconde demande : c'est un
     * conflit d'ETAT (la transition prospect -> client est deja engagee),
     * porte par le meme code que les autres refus de transition (aucun code
     * dedie n'est publie par ARCHI-L2 pour ce cas precis).
     */
    private function verifierAucuneDemandeEnAttente(Tiers $tiers): void
    {
        $demandeEnAttente = HistoriqueStatutTiers::query()
            ->where('tiers_id', $tiers->getKey())
            ->where('nouveau_statut', 'client')
            ->whereNull('valide_par')
            ->exists();

        if ($demandeEnAttente) {
            throw new ConflitDonnees(
                'transition_statut_interdite',
                'Une demande de conversion est deja en attente pour ce tiers.'
            );
        }
    }

    /**
     * @param  array{rccm: string, compte_contribuable: string, adresse_facturation: string, contact_facturation_id: int, conditions_paiement: string}  $donneesFacturation
     */
    private function enregistrerFacturationEtStatut(
        Tiers $tiers,
        array $donneesFacturation,
        Utilisateur $auteur,
        ?int $pisteId,
        ?int $devisId,
        bool $validationActive,
    ): void {
        $tiers->fill([
            'rccm' => $donneesFacturation['rccm'],
            'compte_contribuable' => $donneesFacturation['compte_contribuable'],
            'adresse_facturation' => $donneesFacturation['adresse_facturation'],
            'contact_facturation_id' => $donneesFacturation['contact_facturation_id'],
            'conditions_paiement' => $donneesFacturation['conditions_paiement'],
            'updated_by' => $auteur->getKey(),
        ]);

        if (! $validationActive) {
            $tiers->statut = 'client';
            $tiers->converti_at = now();
            $tiers->piste_origine_id = $pisteId;
            $tiers->devis_origine_id = $devisId;
        }

        $tiers->save();
    }

    /**
     * POST /tiers/{id}/conversion/valider — reserve a l'encadrement
     * (TiersPolicy::validerConversion), jamais au commercial demandeur.
     */
    public function valider(Tiers $tiers, Utilisateur $valideur): HistoriqueStatutTiers
    {
        return DB::transaction(function () use ($tiers, $valideur): HistoriqueStatutTiers {
            $demande = HistoriqueStatutTiers::query()
                ->where('tiers_id', $tiers->getKey())
                ->where('nouveau_statut', 'client')
                ->orderByDesc('date')
                ->first();

            if ($demande === null) {
                throw new ConflitDonnees('conversion_sans_demande', 'Aucune demande de conversion pour ce tiers.');
            }

            if ($demande->valide_par !== null) {
                throw new ConflitDonnees('conversion_deja_validee', 'Cette demande de conversion est deja validee.');
            }

            // ADR-L2-04 point (3) — valide_par est la SEULE colonne de
            // core.historique_statut_tiers modifiable apres insertion :
            // EXCEPTION NOMMEE a la regle append-only de cette table.
            $demande->valide_par = $valideur->getKey();
            $demande->updated_by = $valideur->getKey();
            $demande->save();

            $tiers->statut = 'client';
            $tiers->converti_at = now();
            $tiers->piste_origine_id = $demande->piste_id;
            $tiers->devis_origine_id = $demande->devis_id;
            $tiers->updated_by = $valideur->getKey();
            $tiers->save();

            return $demande;
        });
    }

    private function verifierContactAppartientAuTiers(Tiers $tiers, int $contactFacturationId): void
    {
        $appartient = Contact::query()
            ->where('id', $contactFacturationId)
            ->where('tiers_id', $tiers->getKey())
            ->exists();

        if (! $appartient) {
            throw new DonneeInvalideMetier(
                'contact_hors_tiers',
                "Le contact de facturation n'appartient pas a ce tiers.",
                ['contact_facturation_id' => ["Le contact de facturation n'appartient pas a ce tiers."]],
            );
        }
    }
}
