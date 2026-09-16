<?php

namespace Database\Factories\Core;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Core\Models\Devis;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Piste;

/**
 * @extends Factory<Devis>
 */
class DevisFactory extends Factory
{
    protected $model = Devis::class;

    public function definition(): array
    {
        return [
            'filiale_id' => Filiale::factory(),
            'piste_id' => Piste::factory(),
            'version' => 1,
            'statut' => 'brouillon',
            'total_ht' => 0,
            'total_tva' => 0,
            'total_ttc' => 0,
            'total_recurrent_mensuel_ht' => 0,
            'devise' => 'XOF',
            'remise_globale' => 0,
            'externe' => false,
        ];
    }

    public function emis(): static
    {
        return $this->state(fn (array $attributes): array => [
            'statut' => 'emis',
            'date_emission' => now()->toDateString(),
            'total_ht' => 1000000,
            'total_tva' => 180000,
            'total_ttc' => 1180000,
        ]);
    }
}
