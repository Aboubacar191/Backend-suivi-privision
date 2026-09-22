<?php

namespace Database\Factories\Suivi;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Core\Models\Filiale;
use Modules\Suivi\Models\TexteType;

/**
 * @extends Factory<TexteType>
 */
class TexteTypeFactory extends Factory
{
    protected $model = TexteType::class;

    public function definition(): array
    {
        return [
            'filiale_id' => Filiale::factory(),
            'cle' => strtolower($this->faker->unique()->bothify('texte_??##')),
            'contenu' => $this->faker->paragraph(),
        ];
    }
}
