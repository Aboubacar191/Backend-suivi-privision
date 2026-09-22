<?php

namespace Database\Factories\Core;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\ParametreFiliale;

/**
 * @extends Factory<ParametreFiliale>
 */
class ParametreFilialeFactory extends Factory
{
    protected $model = ParametreFiliale::class;

    public function definition(): array
    {
        return [
            'filiale_id' => Filiale::factory(),
            'cle' => 'delai_piste_dormante_jours',
            'valeur' => '30',
            'type' => 'entier',
            'module' => 'core',
        ];
    }
}
