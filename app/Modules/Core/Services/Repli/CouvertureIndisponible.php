<?php

namespace Modules\Core\Services\Repli;

use Modules\Core\Contracts\FournisseurCouvertureDecisionnelle;

/**
 * ARCHI-L3 § ADR-L3-02 — repli PAR DEFAUT, lie dans CoreServiceProvider tant
 * que Modules\Suivi n'a pas remplace la liaison dans
 * SuiviServiceProvider::register(). C'est le comportement d'une installation
 * « Pilocom seul » (EF-P1.5) : le schema suivi n'existe meme pas en base, la
 * couverture ne peut jamais etre calculee, RG-P06 reste saisi manuellement.
 */
final class CouvertureIndisponible implements FournisseurCouvertureDecisionnelle
{
    public function pourPiste(int $pisteId): ?string
    {
        return null;
    }
}
