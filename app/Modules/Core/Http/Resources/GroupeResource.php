<?php

namespace Modules\Core\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\URL;
use Modules\Core\Models\Groupe;

/**
 * Audit du 2026-12-07 (audit admin_groupe) — GET/PATCH /groupe (EF-1.1,
 * GroupePolicy deja presente mais jamais reliee a une route). Liste blanche
 * des champs publics, MEME PATRON EXACT QUE FilialeResource : logo_path ne
 * sort jamais de cette Resource (CLAUDE.md § 4), remplace par logo_url/
 * logo_url_expire_at, URL signee recalculee a chaque serialisation.
 *
 * @mixin Groupe
 */
class GroupeResource extends JsonResource
{
    private const DUREE_VALIDITE_LOGO_SECONDES = 900;

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $logoPath = $this->logo_path;
        $logoExpireAt = $logoPath !== null
            ? now()->addSeconds(self::DUREE_VALIDITE_LOGO_SECONDES)
            : null;

        return [
            'id' => $this->id,
            'raison_sociale' => $this->raison_sociale,
            'devise_consolidation' => $this->devise_consolidation,
            'logo_url' => $logoPath !== null
                ? URL::temporarySignedRoute('groupe.logo', $logoExpireAt)
                : null,
            'logo_url_expire_at' => $logoExpireAt?->toJSON(),
            'actif' => $this->actif,
            'created_at' => $this->created_at?->toJSON(),
            'updated_at' => $this->updated_at?->toJSON(),
        ];
    }
}
