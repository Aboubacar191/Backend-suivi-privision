<?php

namespace Modules\Core\Services\Repli;

use Modules\Core\Contracts\FournisseurPortefeuillePistes;

/**
 * ARCHI-L1 § contrats_reportes.RG_23_et_EF_1_7 — repli PAR DEFAUT de L1, lie
 * dans CoreServiceProvider. Le NOM de la classe dit l'etat du systeme a qui
 * ouvre le conteneur : la capacite « portefeuille de pistes » est
 * indisponible tant que core.piste (L2) n'existe pas.
 */
final class PortefeuillePistesIndisponible implements FournisseurPortefeuillePistes
{
    public function pistesActivesDe(int $utilisateurId): ?int
    {
        return null;
    }

    public function transfererPistesActives(int $source, array $repartition): ?int
    {
        return null;
    }
}
