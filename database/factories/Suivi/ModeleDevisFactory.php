<?php

namespace Database\Factories\Suivi;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Core\Models\Filiale;
use Modules\Suivi\Models\ModeleDevis;

/**
 * @extends Factory<ModeleDevis>
 */
class ModeleDevisFactory extends Factory
{
    protected $model = ModeleDevis::class;

    public function definition(): array
    {
        return [
            'filiale_id' => Filiale::factory(),
            'entete' => null,
            'pied' => null,
            'mentions_legales' => null,
            'logo_path' => null,
        ];
    }
}
