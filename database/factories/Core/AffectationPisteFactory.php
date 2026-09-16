<?php

namespace Database\Factories\Core;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Core\Models\AffectationPiste;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Piste;
use Modules\Core\Models\Utilisateur;

/**
 * @extends Factory<AffectationPiste>
 */
class AffectationPisteFactory extends Factory
{
    protected $model = AffectationPiste::class;

    public function definition(): array
    {
        return [
            'filiale_id' => Filiale::factory(),
            'piste_id' => Piste::factory(),
            'utilisateur_id' => Utilisateur::factory(),
            'role' => 'porteur',
            'date_debut' => now()->toDateString(),
            'date_fin' => null,
            'attribue_par' => Utilisateur::factory(),
        ];
    }

    public function coCommercial(): static
    {
        return $this->state(fn (array $attributes): array => ['role' => 'co_commercial']);
    }

    public function terminee(): static
    {
        return $this->state(fn (array $attributes): array => ['date_fin' => now()->toDateString()]);
    }
}
