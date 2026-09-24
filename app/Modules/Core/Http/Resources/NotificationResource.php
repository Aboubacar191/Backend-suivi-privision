<?php

namespace Modules\Core\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Core\Models\Notification;

/**
 * API-L7 components.schemas.Notification — liste BLANCHE stricte
 * (CLAUDE.md § 4). CE QUI N'EST PAS EXPOSE, ET POURQUOI (contrat) :
 * destinataire_id (vaut TOUJOURS l'appelant, l'exposer suggererait qu'il
 * pourrait valoir autre chose) ; created_by/updated_by (colonne absente,
 * une notification n'a pas d'auteur metier) ; updated_at (sans usage
 * client, lu_at l'exprime deja).
 *
 * objet_type ET objet_id SONT RENDUS TELS QUELS, OPAQUES (ADR-L7-01) :
 * AUCUN morphTo, AUCUNE resolution, AUCUN objet imbrique — le client
 * construit le lien lui-meme.
 *
 * @mixin Notification
 */
class NotificationResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'filiale_id' => $this->filiale_id,
            'type' => $this->type,
            'canal' => $this->canal,
            'titre' => $this->titre,
            'message' => $this->message,
            'objet_type' => $this->objet_type,
            'objet_id' => $this->objet_id,
            'statut_envoi' => $this->statut_envoi,
            'envoye_at' => $this->envoye_at?->toJSON(),
            'lu_at' => $this->lu_at?->toJSON(),
            'created_at' => $this->created_at?->toJSON(),
        ];
    }
}
