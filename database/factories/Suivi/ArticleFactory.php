<?php

namespace Database\Factories\Suivi;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Core\Models\CategorieSolution;
use Modules\Core\Models\Filiale;
use Modules\Suivi\Models\Article;

/**
 * @extends Factory<Article>
 */
class ArticleFactory extends Factory
{
    protected $model = Article::class;

    public function definition(): array
    {
        return [
            'filiale_id' => Filiale::factory(),
            'categorie_solution_id' => CategorieSolution::factory(),
            'reference' => strtoupper($this->faker->unique()->bothify('ART-####??')),
            'designation' => $this->faker->words(3, true),
            'description' => null,
            'type' => $this->faker->randomElement(['materiel', 'licence', 'service', 'abonnement']),
            'unite' => 'unite',
            'prix_ht' => $this->faker->numberBetween(10000, 5000000), // FCFA entier
            'taux_tva' => '18.00',
            'prix_plancher' => null,
            'remise_max' => null,
            'prix_revient' => null,
            'recurrent' => false,
            'periodicite' => null,
            'duree_engagement_defaut' => null,
            'actif' => true,
        ];
    }

    public function recurrent(): static
    {
        return $this->state(fn (array $attributes): array => [
            'recurrent' => true,
            'periodicite' => 'mensuel',
        ]);
    }
}
