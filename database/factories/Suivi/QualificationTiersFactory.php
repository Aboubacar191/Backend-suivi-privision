<?php

namespace Database\Factories\Suivi;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Tiers;
use Modules\Suivi\Models\QualificationTiers;

/**
 * @extends Factory<QualificationTiers>
 */
class QualificationTiersFactory extends Factory
{
    protected $model = QualificationTiers::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'filiale_id' => Filiale::factory(),
            'tiers_id' => Tiers::factory(),
            'groupe_appartenance' => 'Groupe Alpha Holding',
            'forme_juridique' => 'SA',
            'capital_social' => 50_000_000,
            'part_actionnariat_prive' => '80.00',
            'part_actionnariat_public' => '20.00',
            'nombre_filiales' => 3,
            'nombre_agences' => 12,
            'date_creation_entreprise' => '2015-06-01',
            'created_by' => null,
            'updated_by' => null,
        ];
    }
}
