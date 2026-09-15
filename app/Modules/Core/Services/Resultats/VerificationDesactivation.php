<?php

namespace Modules\Core\Services\Resultats;

/**
 * ARCHI-L1 § contrats_reportes.RG_23_et_EF_1_7, ADR-L1-07 — resultat readonly
 * rendu par Modules\Core\Services\DesactivationUtilisateur.
 *
 * `verifications` porte, pour chaque fournisseur interroge, l'un de :
 * 'conforme' (zero engagement), 'bloquant' (engagement > 0, ce fournisseur a
 * pu se prononcer), 'indisponible' (le fournisseur n'a pas pu se prononcer,
 * ?int rendu null). `avertissements` est la liste des messages a renvoyer au
 * client quand au moins une verification est indisponible.
 */
final readonly class VerificationDesactivation
{
    /**
     * @param  array<string, string>  $verifications  cle = 'pistes_actives'|'comptes_detenus', valeur = 'conforme'|'bloquant'|'indisponible'
     * @param  list<array{code: string, message: string}>  $avertissements
     */
    public function __construct(
        public EtatVerification $etat,
        public array $verifications,
        public array $avertissements,
    ) {}

    public function estBloquante(): bool
    {
        return $this->etat === EtatVerification::Bloquant;
    }
}
