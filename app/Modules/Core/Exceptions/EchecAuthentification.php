<?php

namespace Modules\Core\Exceptions;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

/**
 * ARCHI-L1 § standards.identification_negative — un echec d'identification
 * (mot de passe errone, e-mail inconnu OU compte inactif) renvoie TOUJOURS
 * le meme message : ne jamais laisser deviner LAQUELLE des trois causes
 * s'applique (OWASP A07, enumeration de comptes). CA-12 : un compte inactif
 * n'emet aucun jeton, et recoit cette meme exception generique.
 */
class EchecAuthentification extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('Identifiants invalides.');
    }

    /**
     * Rendu HTTP par defaut (ARCHI-L1 § standards.enveloppe_erreur). Un
     * futur controleur peut catcher cette exception et rendre sa propre
     * reponse ; a defaut, ce rendu s'applique.
     */
    public function render(Request $request): JsonResponse
    {
        return response()->json([
            'message' => $this->getMessage(),
            'code' => 'EF-1.3',
        ], 401);
    }
}
