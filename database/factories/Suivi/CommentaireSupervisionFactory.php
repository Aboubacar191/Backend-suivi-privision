<?php

namespace Database\Factories\Suivi;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Piste;
use Modules\Core\Models\Utilisateur;
use Modules\Suivi\Models\CommentaireSupervision;

/**
 * @extends Factory<CommentaireSupervision>
 */
class CommentaireSupervisionFactory extends Factory
{
    protected $model = CommentaireSupervision::class;

    public function definition(): array
    {
        return [
            'filiale_id' => Filiale::factory(),
            'piste_id' => Piste::factory(),
            'auteur_id' => Utilisateur::factory(),
            'texte' => $this->faker->paragraph(2),
        ];
    }
}
