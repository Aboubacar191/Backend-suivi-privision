<?php

namespace Database\Factories\Core;

use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\Hash;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Utilisateur;

/**
 * @extends Factory<Utilisateur>
 */
class UtilisateurFactory extends Factory
{
    protected $model = Utilisateur::class;

    /**
     * ADR-L1-10.consequences_acceptees — Argon2id (64 Mio, 4 iterations) est
     * nettement plus lent que bcrypt : on hache UNE fois par suite de tests
     * et on reutilise le hachage, plutot que d'abaisser les parametres (ce
     * qui mesurerait autre chose que la production). Le cast 'hashed' du
     * modele detecte une valeur deja hachee (Hash::isHashed()) et ne la
     * rehache pas.
     */
    private static ?string $hachageMemoise = null;

    public function definition(): array
    {
        return [
            'filiale_id' => Filiale::factory(),
            'equipe_id' => null,
            'nom' => $this->faker->lastName(),
            'prenom' => $this->faker->firstName(),
            'email' => $this->faker->unique()->safeEmail(),
            'telephone' => null,
            'fonction' => null,
            'password' => self::$hachageMemoise ??= Hash::make('Mot-de-passe-Test-1234!'),
            'deux_facteurs' => false,
            'taux_remise_max' => null,
            'actif' => true,
            'derniere_connexion_at' => null,
        ];
    }

    public function inactif(): static
    {
        return $this->state(fn (array $attributes): array => ['actif' => false]);
    }

    /**
     * ADR-L1-04 — compte groupe : filiale_id NULL (admin_groupe,
     * dirigeant_groupe).
     */
    public function compteGroupe(): static
    {
        return $this->state(fn (array $attributes): array => ['filiale_id' => null, 'equipe_id' => null]);
    }

    public static function motDePasseClair(): string
    {
        return 'Mot-de-passe-Test-1234!';
    }
}
