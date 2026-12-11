<?php

namespace Modules\Suivi\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Suivi\Models\TexteType;

/**
 * Ecran 96 « Textes types » — GET/POST/PATCH /referentiels/textes-types.
 * Liste blanche : id, cle, contenu, created_at, updated_at. filiale_id,
 * created_by, updated_by NE SORTENT PAS (CLAUDE.md § 4 — liste blanche,
 * jamais une liste noire) : aucun de ces trois champs n'a d'usage cote
 * ecran, et filiale_id en particulier est deja implicite (la liste est
 * toujours celle de la filiale courante de l'appelant).
 *
 * @mixin TexteType
 */
class TexteTypeResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'cle' => $this->cle,
            'contenu' => $this->contenu,
            'created_at' => $this->created_at?->toJSON(),
            'updated_at' => $this->updated_at?->toJSON(),
        ];
    }
}
