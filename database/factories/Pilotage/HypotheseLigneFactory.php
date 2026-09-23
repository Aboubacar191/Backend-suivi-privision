<?php

namespace Database\Factories\Pilotage;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Core\Models\Filiale;
use Modules\Pilotage\Models\HypotheseLigne;
use Modules\Pilotage\Models\JeuHypotheses;
use Modules\Pilotage\Models\LigneOffre;

/**
 * @extends Factory<HypotheseLigne>
 */
class HypotheseLigneFactory extends Factory
{
    protected $model = HypotheseLigne::class;

    /**
     * pilotage.ligne_offre N'A PAS DE FACTORY dans ce depot (aucune, depuis
     * L5 : voir les tests de L5, qui la creent toujours en direct via
     * LigneOffre::query()->create()). Meme geste ici : le CLOSURE recoit le
     * tableau d'attributs DEJA RESOLU pour les cles qui le PRECEDENT dans
     * ce tableau (Illuminate\Database\Eloquent\Factories\Factory::
     * expandAttributes), ce qui permet de rattacher la ligne d'offre a la
     * MEME filiale que filiale_id sans dependance circulaire.
     */
    public function definition(): array
    {
        return [
            'filiale_id' => Filiale::factory(),
            'jeu_id' => JeuHypotheses::factory(),
            'ligne_offre_id' => fn (array $attributes): int => LigneOffre::query()->create([
                'filiale_id' => $attributes['filiale_id'],
                'libelle' => 'Ligne '.$this->faker->unique()->numerify('####'),
            ])->getKey(),
            'part' => '0.2500',
            'ticket_moyen' => 10_000_000,
        ];
    }
}
