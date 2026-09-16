<?php

namespace Tests\Support;

use Modules\Core\Contracts\ExposeFilialesAutorisees;

/**
 * Double de test honorant le contrat Modules\Core\Contracts\ExposeFilialesAutorisees
 * (RGL0-05, CA-04). C'est une implementation MINIMALE de test, pas une
 * simulation de la matrice de roles de docs/securite-droits.md § 2 : cette
 * matrice depend de core.utilisateur, absent avant le lot L1.
 *
 * ARCHI-L1-ADDENDUM, ADR-L1-11 — $perimetreCommercial est un ensemble
 * INDEPENDANT de $filiales (le perimetre de structure) : par defaut il vaut
 * $filiales pour ne pas casser les tests existants qui ne distinguent pas
 * les deux natures, mais un appelant qui teste specifiquement le contenu
 * commercial le fournit explicitement.
 */
class UtilisateurAvecFiliales extends UtilisateurFictif implements ExposeFilialesAutorisees
{
    /** @var list<int> */
    private readonly array $perimetreCommercial;

    /**
     * @param  list<int>  $filiales
     * @param  list<int>|null  $perimetreCommercial
     */
    public function __construct(private readonly array $filiales, int $id = 1, ?array $perimetreCommercial = null)
    {
        parent::__construct($id);

        $this->perimetreCommercial = $perimetreCommercial ?? $filiales;
    }

    public function filialesAutorisees(): array
    {
        return $this->filiales;
    }

    public function filialeId(): ?int
    {
        return $this->filiales[0] ?? null;
    }

    public function perimetreCommercial(): array
    {
        return $this->perimetreCommercial;
    }

    public function superviseFiliale(int $filialeId): bool
    {
        return in_array($filialeId, $this->perimetreCommercial, true);
    }
}
