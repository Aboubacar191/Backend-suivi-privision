<?php

namespace Modules\Core\Contracts;

/**
 * ARCHI-L1 § contrats_reportes.RG_23_et_EF_1_7, ADR-L1-07 — RG-23, EF-1.7.
 *
 * core.piste et core.affectation_piste n'existent pas en L1 (lot L2) : cette
 * interface pose le CONTRAT sans en simuler l'implementation. Le repli par
 * defaut de L1 est Modules\Core\Services\Repli\PortefeuillePistesIndisponible,
 * liee dans CoreServiceProvider ; Modules\Core (L2) la remplacera par une
 * implementation reelle des que core.piste existe.
 *
 * LE TYPE PORTE LA DISTINCTION (?int, jamais int ni bool) : null signifie
 * « je ne peux pas repondre », 0 signifie « j'ai compte, il n'y en a pas ».
 * Confondre les deux serait exactement l'autorisation silencieuse que RG-23
 * interdit.
 */
interface FournisseurPortefeuillePistes
{
    /**
     * RG-23 — nombre de pistes actives dont l'utilisateur est PORTEUR.
     * NULL = la capacite n'existe pas encore (L1). ZERO = compte reel, aucune
     * piste active.
     */
    public function pistesActivesDe(int $utilisateurId): ?int;

    /**
     * EF-1.7 — transfert en masse des pistes actives d'un commercial sortant
     * vers un ou plusieurs commerciaux de reprise, AVANT desactivation.
     * NULL = la capacite n'existe pas. Aucune route de L1 n'appelle cette
     * methode : elle est declaree pour que le service de desactivation
     * puisse dire au client SI le transfert est possible.
     *
     * @param  array<int, int>  $repartition  utilisateur_id cible => nombre de pistes
     */
    public function transfererPistesActives(int $source, array $repartition): ?int;
}
