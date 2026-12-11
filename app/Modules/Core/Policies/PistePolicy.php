<?php

namespace Modules\Core\Policies;

use Modules\Core\Models\Filiale;
use Modules\Core\Models\Piste;
use Modules\Core\Models\Utilisateur;
use Modules\Core\Policies\Concerns\RolesCumules;
use Modules\Core\Policies\Concerns\VerifiePerimetre;

/**
 * ARCHI-L2 § ADR-L2-02 — squelette impose, voir Modules\Core\Policies\TiersPolicy
 * pour le docbloc complet des invariants (GARDE 1, GARDE 2, monotonie).
 *
 * view() est recopiee A LA LETTRE de la forme exacte donnee par ADR-L2-02.
 *
 * AUCUNE methode delete/supprimer : la sortie est archive=true
 * (PistePolicy::archiver), jamais une suppression physique (RG-22).
 */
class PistePolicy
{
    public function viewAny(Utilisateur $utilisateur): bool
    {
        return RolesCumules::unAuMoins($utilisateur, fn (string $role): bool => match ($role) {
            'commercial', 'responsable_commercial', 'dg_filiale', 'dirigeant_groupe', 'admin_groupe' => true,
            default => false,
        });
    }

    /**
     * RG-06, CA-19, ADR-L1-11, ADR-L2-02 — forme exacte imposee.
     */
    public function view(Utilisateur $utilisateur, Piste $piste): bool
    {
        return RolesCumules::unAuMoins($utilisateur, fn (string $role): bool => match ($role) {
            'commercial' => $piste->porteur_id === $utilisateur->id || $piste->estCoCommercial($utilisateur),
            'responsable_commercial' => $piste->releveDUneDesEquipes($utilisateur->equipeIdsDirigees()),
            'dg_filiale' => $utilisateur->filiale_id !== null && $utilisateur->filiale_id === $piste->filiale_id,
            'dirigeant_groupe' => $utilisateur->superviseFiliale($piste->filiale_id),
            'admin_groupe' => false,
            default => false,
        });
    }

    /**
     * GET /pistes?filiale_id=.. — gardien EXPLICITE d'un filtre par filiale,
     * distinct de viewAny() (qui n'autorise que l'acces general a la liste,
     * deja bornee en silence au perimetre de l'appelant par
     * Piste::visiblesPar()). Audit du 2026-12-09 (simulation SC-11, CU-54
     * E1, RG-06/X-04-ET-06) : sans ce gardien, demander une filiale HORS
     * perimetre ne rendait ni refus ni journal — Piste::visiblesPar()
     * l'excluait deja en silence, le serveur n'etait jamais interroge sur
     * CETTE filiale precise pour en refuser explicitement l'acces. Passe
     * PAR VerifiePerimetre (jamais un appel direct a superviseFiliale()/
     * filiale_id ici) : c'est lui qui journalise le refus (JournalAudit::
     * refusPerimetre), pas cette methode. objetType=Filiale::class,
     * objetId=$filialeId — MEME CONVENTION que FilialePolicy::view() : l'objet
     * refuse est LA FILIALE elle-meme. chk_journal_audit_objet (mesuree en
     * direct le 2026-12-09) exige objet_type ET objet_id ensemble ou AUCUN
     * DES DEUX — un objet_type seul (ex. 'piste'), sans objet_id, viole la
     * contrainte et fait echouer l'INSERT (QueryException, intercepte et
     * journalisee en Log::critical par JournalAudit::enregistrer() — la
     * reponse HTTP 403 part donc quand meme, mais SANS AUCUNE trace ecrite :
     * piege a eviter pour tout futur appelant de VerifiePerimetre).
     */
    public function viewListeFiliale(Utilisateur $utilisateur, int $filialeId): bool
    {
        return RolesCumules::unAuMoins($utilisateur, fn (string $role): bool => match ($role) {
            'commercial', 'responsable_commercial', 'dg_filiale' => VerifiePerimetre::estSaFiliale($utilisateur, $filialeId, Filiale::class, $filialeId),
            'dirigeant_groupe' => VerifiePerimetre::superviseCetteFiliale($utilisateur, $filialeId, Filiale::class, $filialeId),
            'admin_groupe' => false,
            default => false,
        });
    }

    public function create(Utilisateur $utilisateur): bool
    {
        return RolesCumules::unAuMoins($utilisateur, fn (string $role): bool => match ($role) {
            'commercial', 'responsable_commercial', 'dg_filiale' => true,
            default => false,
        });
    }

    public function update(Utilisateur $utilisateur, Piste $piste): bool
    {
        return RolesCumules::unAuMoins($utilisateur, fn (string $role): bool => match ($role) {
            'commercial' => $piste->porteur_id === $utilisateur->id || $piste->estCoCommercial($utilisateur),
            'responsable_commercial' => $piste->releveDUneDesEquipes($utilisateur->equipeIdsDirigees()),
            'dg_filiale' => $utilisateur->filiale_id !== null && $utilisateur->filiale_id === $piste->filiale_id,
            'admin_groupe' => false,
            default => false,
        });
    }

    /**
     * RG-13, RG-16 — Core\Services\TransitionStatutPiste.
     */
    public function changerStatut(Utilisateur $utilisateur, Piste $piste): bool
    {
        return RolesCumules::unAuMoins($utilisateur, fn (string $role): bool => match ($role) {
            'commercial' => $piste->porteur_id === $utilisateur->id || $piste->estCoCommercial($utilisateur),
            'responsable_commercial' => $piste->releveDUneDesEquipes($utilisateur->equipeIdsDirigees()),
            'dg_filiale' => $utilisateur->filiale_id !== null && $utilisateur->filiale_id === $piste->filiale_id,
            'admin_groupe' => false,
            default => false,
        });
    }

    /**
     * RG-02, EF-7.2, EF-7.6 — Core\Services\AffectationPiste. La
     * reaffectation reste un pouvoir de l'encadrement, pas du porteur
     * lui-meme (il ne s'auto-remplace pas) : PAS de branche 'commercial'.
     */
    public function changerPorteur(Utilisateur $utilisateur, Piste $piste): bool
    {
        return RolesCumules::unAuMoins($utilisateur, fn (string $role): bool => match ($role) {
            'responsable_commercial' => $piste->releveDUneDesEquipes($utilisateur->equipeIdsDirigees()),
            'dg_filiale' => $utilisateur->filiale_id !== null && $utilisateur->filiale_id === $piste->filiale_id,
            'admin_groupe' => false,
            default => false,
        });
    }

    public function archiver(Utilisateur $utilisateur, Piste $piste): bool
    {
        return RolesCumules::unAuMoins($utilisateur, fn (string $role): bool => match ($role) {
            'commercial' => $piste->porteur_id === $utilisateur->id || $piste->estCoCommercial($utilisateur),
            'responsable_commercial' => $piste->releveDUneDesEquipes($utilisateur->equipeIdsDirigees()),
            'dg_filiale' => $utilisateur->filiale_id !== null && $utilisateur->filiale_id === $piste->filiale_id,
            'admin_groupe' => false,
            default => false,
        });
    }
}
