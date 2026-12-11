<?php

namespace Modules\Suivi\Services;

use Illuminate\Support\Facades\DB;
use Modules\Core\Models\Tiers;
use Modules\Core\Models\Utilisateur;
use Modules\Suivi\Models\QualificationTiers as ModeleQualificationTiers;

/**
 * Decision LLM Council D3 (16/11/2026) — lecture et mise a jour idempotente
 * (upsert 1:1) de suivi_qualification_tiers pour un tiers.
 */
class QualificationTiers
{
    public function consulter(Tiers $tiers): ModeleQualificationTiers
    {
        $existante = ModeleQualificationTiers::query()
            ->where('tiers_id', $tiers->getKey())
            ->first();

        if ($existante !== null) {
            return $existante;
        }

        return new ModeleQualificationTiers([
            'filiale_id' => $tiers->filiale_id,
            'tiers_id' => $tiers->getKey(),
            'groupe_appartenance' => null,
            'forme_juridique' => null,
            'capital_social' => null,
            'part_actionnariat_prive' => null,
            'part_actionnariat_public' => null,
            'nombre_filiales' => null,
            'nombre_agences' => null,
            'date_creation_entreprise' => null,
        ]);
    }

    /**
     * @param  array<string, mixed>  $donnees
     */
    public function enregistrer(Tiers $tiers, array $donnees, Utilisateur $auteur): ModeleQualificationTiers
    {
        return DB::transaction(function () use ($tiers, $donnees, $auteur): ModeleQualificationTiers {
            $existante = ModeleQualificationTiers::query()
                ->where('tiers_id', $tiers->getKey())
                ->lockForUpdate()
                ->first();

            if ($existante === null) {
                return ModeleQualificationTiers::query()->create([
                    ...$donnees,
                    'filiale_id' => $tiers->filiale_id,
                    'tiers_id' => $tiers->getKey(),
                    'created_by' => $auteur->getKey(),
                    'updated_by' => $auteur->getKey(),
                ])->refresh();
            }

            $existante->fill([
                ...$donnees,
                'updated_by' => $auteur->getKey(),
            ])->save();

            return $existante->refresh();
        });
    }
}
