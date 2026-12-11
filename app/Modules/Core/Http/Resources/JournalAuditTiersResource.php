<?php

namespace Modules\Core\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Core\Http\Resources\Concerns\FormateDate;
use Modules\Core\Models\JournalAudit;

/**
 * API-L2 components.schemas.EntreeJournalAuditTiers — projection de
 * Modules\Core\Models\JournalAudit pour GET /tiers/{id}/journal-audit
 * (JournalAuditController::pourTiers, AJOUTE le 08/10/2026, onglet
 * « Historique » de la fiche tiers, ecran 26).
 *
 * LISTE BLANCHE DELIBEREMENT PLUS ETROITE QUE JournalAuditResource
 * (CLAUDE.md § 4) : pas de sauf(['ip']), une projection distincte.
 *   - ip RETIREE : donnee de securite/forensique, pas une information
 *     commerciale (demande explicite de la mission).
 *   - utilisateur reduit a UtilisateurResumeResource (id, nom, prenom) :
 *     ni e-mail ni filiale, superflus pour ce public et cette route n'a de
 *     toute facon pas besoin d'une Policy d'administration pour s'ouvrir
 *     (voir le controleur) — la minimisation des champs rendus reste une
 *     protection independante de l'autorisation d'acces.
 *
 * `utilisateur` est charge via with('utilisateur') par
 * JournalAuditController::pourTiers() ; null pour une ligne console/systeme
 * (utilisateur_id absent, cas documente sur le modele).
 *
 * @mixin JournalAudit
 */
class JournalAuditTiersResource extends JsonResource
{
    use FormateDate;

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $acteur = $this->resource->getAttribute('utilisateur');

        return [
            'id' => $this->id,
            'action' => $this->action,
            'objet_type' => $this->objet_type,
            'objet_id' => $this->objet_id,
            'avant' => $this->avant,
            'apres' => $this->apres,
            'date' => $this->dateVersJson($this->resource->getAttribute('date')),
            'utilisateur' => $acteur === null ? null : (new UtilisateurResumeResource($acteur))->resolve($request),
        ];
    }
}
