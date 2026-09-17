<?php

namespace Modules\Core\Exceptions;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

/**
 * ARCHI-L2 § standards.enveloppe_erreur — 422 metier generique, { message,
 * code, erreurs }, pour une entree structurellement valide mais qui viole une
 * regle de gestion que seul un SERVICE peut verifier (jamais une base : RG-10
 * — date_activite_future, now() n'est pas immutable ; ADR-L2-04 point (2) —
 * contact_hors_tiers, fenetre TOCTOU entre la validation de la FormRequest et
 * l'ecriture). Un 422 se distingue d'un 409 : il signale une entree invalide,
 * pas un conflit d'etat — le front rejoue apres correction, il ne propose pas
 * un arbitrage.
 */
class DonneeInvalideMetier extends RuntimeException
{
    /**
     * @param  array<string, list<string>>  $erreurs
     */
    public function __construct(public readonly string $codeMetier, string $message, private readonly array $erreurs = [])
    {
        parent::__construct($message);
    }

    public function render(Request $request): JsonResponse
    {
        return response()->json([
            'message' => $this->getMessage(),
            'code' => $this->codeMetier,
            // CORRECTIF L2c : la cle etait 'erreurs' (francais), alors
            // qu'API-L2 components.schemas.ErreurValidation (repris
            // d'API-L1) exige 'errors' — meme enveloppe que la validation
            // native Laravel. Aucun test existant ne portait sur render()
            // avant correction (verifie : seuls des tests de service lisent
            // ->codeMetier) ; mise en conformite de forme, pas une
            // reecriture de regle metier — signalee au rapport de livraison.
            'errors' => $this->erreurs,
        ], 422);
    }
}
