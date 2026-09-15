<?php

namespace Modules\Core\Exceptions;

use RuntimeException;

/**
 * ARCHI-L1 § modele_donnees « core.equipe » — « le service verifie que
 * responsable_id [et, par extension, tout membre affecte via equipe_id]
 * designe un utilisateur DE LA MEME filiale ». Levee par
 * Modules\Core\Services\ServiceUtilisateur quand l'equipe fournie
 * n'appartient pas a la filiale de l'utilisateur en cours de creation.
 */
class EquipeHorsFiliale extends RuntimeException
{
    public function __construct()
    {
        parent::__construct("L'equipe designee n'appartient pas a la filiale de l'utilisateur.");
    }
}
