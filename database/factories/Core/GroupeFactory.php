<?php

namespace Database\Factories\Core;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Core\Models\Groupe;

/**
 * @extends Factory<Groupe>
 */
class GroupeFactory extends Factory
{
    protected $model = Groupe::class;

    public function definition(): array
    {
        return [
            'raison_sociale' => $this->faker->company(),
            'devise_consolidation' => 'XOF',
            'logo_path' => null,
            'actif' => true,
        ];
    }
}
