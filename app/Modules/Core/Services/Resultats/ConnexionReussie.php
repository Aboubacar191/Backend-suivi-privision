<?php

namespace Modules\Core\Services\Resultats;

use Laravel\Sanctum\NewAccessToken;
use Modules\Core\Models\Utilisateur;

/**
 * US-11, CA-11 — resultat readonly d'une connexion reussie. Evite de faire
 * transiter un tableau non type (mixed) hors du service, ce que Larastan
 * niveau 6 signalerait.
 */
final readonly class ConnexionReussie
{
    public function __construct(
        public Utilisateur $utilisateur,
        public NewAccessToken $jeton,
    ) {}
}
