<?php

namespace Modules\Core\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Core\Http\Resources\Concerns\FormateDate;
use Modules\Core\Models\JournalAudit;

/**
 * Ecran s35 « Journal d'audit », ajoute le 2026-10-01 — projection de
 * Modules\Core\Models\JournalAudit (CLAUDE.md § 4 : toute sortie passe par
 * une Resource). `utilisateur` est charge via with('utilisateur.filiale')
 * par JournalAuditController::index() ; null pour une ligne console/systeme
 * (utilisateur_id absent, cas documente sur le modele).
 *
 * @mixin JournalAudit
 */
class JournalAuditResource extends JsonResource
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
            'ip' => $this->ip,
            'date' => $this->dateVersJson($this->resource->getAttribute('date')),
            'utilisateur' => $acteur === null ? null : [
                'id' => $acteur->id,
                'nom' => $acteur->nom,
                'prenom' => $acteur->prenom,
                'email' => $acteur->email,
                'filiale' => $acteur->filiale === null ? null : [
                    'id' => $acteur->filiale->id,
                    'raison_sociale' => $acteur->filiale->raison_sociale,
                ],
            ],
        ];
    }
}
