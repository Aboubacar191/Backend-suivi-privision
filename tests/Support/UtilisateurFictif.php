<?php

namespace Tests\Support;

use Illuminate\Contracts\Auth\Authenticatable;

/**
 * Double de test minimal pour Illuminate\Contracts\Auth\Authenticatable.
 *
 * N'implemente PAS Modules\Core\Contracts\ExposeFilialesAutorisees : sert a
 * tester le cas d'un utilisateur authentifie qui n'honore pas le contrat
 * de cloisonnement (RGL0-05) — ce qui est la situation reelle de
 * App\Models\User dans ce lot L0, tant que core_utilisateur (lot L1)
 * n'existe pas.
 */
class UtilisateurFictif implements Authenticatable
{
    public function __construct(private readonly int $id = 1) {}

    public function getAuthIdentifierName(): string
    {
        return 'id';
    }

    public function getAuthIdentifier(): int
    {
        return $this->id;
    }

    public function getAuthPasswordName(): string
    {
        return 'password';
    }

    public function getAuthPassword(): string
    {
        return 'hash-factice';
    }

    public function getRememberToken(): ?string
    {
        return null;
    }

    public function setRememberToken($value): void {}

    public function getRememberTokenName(): string
    {
        return 'remember_token';
    }
}
