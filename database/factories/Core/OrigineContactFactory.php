<?php

namespace Database\Factories\Core;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\OrigineContact;

/**
 * @extends Factory<OrigineContact>
 */
class OrigineContactFactory extends Factory
{
    protected $model = OrigineContact::class;

    public function definition(): array
    {
        return [
            'filiale_id' => Filiale::factory(),
            'libelle' => $this->faker->unique()->words(2, true),
            'ordre' => 0,
            'actif' => true,
        ];
    }
}
