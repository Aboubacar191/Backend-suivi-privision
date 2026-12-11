<?php

namespace Modules\Core\Exceptions;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

/**
 * Decision utilisateur du 21/10/2026 (docs/decisions.md) — un dg_filiale
 * restreint (sans admin_groupe cumule, voir
 * Modules\Core\Services\ServiceEquipe::agitEnDgFilialeRestreint()) DOIT
 * affecter un responsable a la creation d'une equipe, et ce responsable DOIT
 * porter le role responsable_commercial. Levee quand responsable_id est
 * absent/null OU designe un utilisateur qui ne porte pas ce role.
 *
 * UNIQUEMENT pour cette branche restreinte : admin_groupe reste couvert par
 * ResponsableHorsFiliale seule (verifierResponsableMemeFiliale(), inchangee,
 * ne verifie toujours pas le role du responsable pour ce role-la — lacune
 * preexistante, hors perimetre de cette mission).
 */
class ResponsableSansRoleAttendu extends RuntimeException
{
    public function __construct()
    {
        parent::__construct("Le responsable designe doit porter le role 'responsable_commercial'.");
    }

    public function render(Request $request): JsonResponse
    {
        return response()->json([
            'message' => $this->getMessage(),
            'errors' => ['responsable_id' => [$this->getMessage()]],
        ], 422);
    }
}
