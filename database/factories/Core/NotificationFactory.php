<?php

namespace Database\Factories\Core;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Notification;
use Modules\Core\Models\Utilisateur;

/**
 * @extends Factory<Notification>
 */
class NotificationFactory extends Factory
{
    protected $model = Notification::class;

    public function definition(): array
    {
        return [
            'filiale_id' => Filiale::factory(),
            'destinataire_id' => Utilisateur::factory(),
            'type' => 'affectation_piste',
            'canal' => 'application',
            'titre' => $this->faker->sentence(4),
            'message' => $this->faker->sentence(12),
            'objet_type' => null,
            'objet_id' => null,
            // Cycle de vie canal 'application' (ARCHI-L7 § notifications.cycle_de_vie) :
            // la ligne nait DEJA DELIVREE.
            'statut_envoi' => 'envoyee',
            'envoye_at' => now(),
            'lu_at' => null,
        ];
    }

    /**
     * Cycle de vie canal 'email' (ARCHI-L7 § notifications.cycle_de_vie) :
     * la ligne nait EN ATTENTE, jamais lue (chk_notification_lu_application_seule).
     */
    public function email(): static
    {
        return $this->state(fn (array $attributes): array => [
            'canal' => 'email',
            'statut_envoi' => 'en_attente',
            'envoye_at' => null,
            'lu_at' => null,
        ]);
    }

    public function envoyee(): static
    {
        return $this->state(fn (array $attributes): array => [
            'statut_envoi' => 'envoyee',
            'envoye_at' => now(),
        ]);
    }

    public function echouee(): static
    {
        return $this->state(fn (array $attributes): array => [
            'statut_envoi' => 'echouee',
            'envoye_at' => null,
        ]);
    }

    public function enAttente(): static
    {
        return $this->state(fn (array $attributes): array => [
            'statut_envoi' => 'en_attente',
            'envoye_at' => null,
        ]);
    }

    public function lue(): static
    {
        return $this->state(fn (array $attributes): array => [
            'lu_at' => now(),
        ]);
    }
}
