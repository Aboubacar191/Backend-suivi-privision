<?php

namespace Modules\Suivi\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\URL;
use Modules\Suivi\Models\DocumentPiste;

/**
 * Decision LLM Council D1 (16/11/2026) — representation JSON d'un document de
 * piste. Le chemin physique sur disque n'est jamais expose (ET-09) : seule
 * une URL signee temporaire (900 secondes) est rendue.
 *
 * @mixin DocumentPiste
 */
class DocumentPisteResource extends JsonResource
{
    private const DUREE_SIGNATURE_SECONDES = 900;

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $expiration = now()->addSeconds(self::DUREE_SIGNATURE_SECONDES);

        return [
            'id' => $this->id,
            'filiale_id' => $this->filiale_id,
            'piste_id' => $this->piste_id,
            'nom_original' => $this->nom_original,
            'mime_type' => $this->mime_type,
            'taille_octets' => $this->taille_octets,
            'archive' => $this->archive,
            'url' => URL::temporarySignedRoute(
                'suivi.documents.telecharger',
                $expiration,
                ['id' => $this->id]
            ),
            'url_expire_at' => $expiration->toJSON(),
            'cree_par' => $this->whenLoaded('createur', fn (): ?array => $this->createur === null ? null : [
                'id' => $this->createur->getKey(),
                'nom' => $this->createur->nom,
                'prenom' => $this->createur->prenom,
            ]),
            'created_at' => $this->created_at->toJSON(),
        ];
    }
}
