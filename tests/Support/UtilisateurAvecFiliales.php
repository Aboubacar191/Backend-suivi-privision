<?php

namespace Tests\Support;

use Modules\Core\Contracts\ExposeFilialesAutorisees;

/**
 * Double de test honorant le contrat Modules\Core\Contracts\ExposeFilialesAutorisees
 * (RGL0-05, CA-04). C'est une implementation MINIMALE de test, pas une
 * simulation de la matrice de roles de docs/securite-droits.md § 2 : cette
 * matrice depend de core.utilisateur, absent avant le lot L1.
 */
class UtilisateurAvecFiliales extends UtilisateurFictif implements ExposeFilialesAutorisees
{
    /** @param list<int> $filiales */
    public function __construct(private readonly array $filiales, int $id = 1)
    {
        parent::__construct($id);
    }

    public function filialesAutorisees(): array
    {
        return $this->filiales;
    }

    public function filialeId(): ?int
    {
        return $this->filiales[0] ?? null;
    }
}
