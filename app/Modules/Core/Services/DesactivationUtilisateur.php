<?php

namespace Modules\Core\Services;

use Modules\Core\Contracts\FournisseurComptesDetenus;
use Modules\Core\Contracts\FournisseurPortefeuillePistes;
use Modules\Core\Models\Utilisateur;
use Modules\Core\Services\Resultats\EtatVerification;
use Modules\Core\Services\Resultats\VerificationDesactivation;

/**
 * ARCHI-L1 § contrats_reportes.RG_23_et_EF_1_7, ADR-L1-07 — CA-20.
 *
 * Le contrat de verification RG-23 est APPELE ici, meme en L1 ou il ne peut
 * pas se prononcer (core_piste et suivi_affectation_compte n'existent pas
 * encore). La desactivation ABOUTIT quand l'etat n'est pas Bloquant — c'est
 * un fait (aucun engagement ne PEUT exister en L1), pas une supposition.
 */
class DesactivationUtilisateur
{
    public function __construct(
        private readonly FournisseurPortefeuillePistes $portefeuillePistes,
        private readonly FournisseurComptesDetenus $comptesDetenus,
        private readonly JournalAudit $journal,
    ) {}

    public function desactiver(Utilisateur $cible, Utilisateur $auteur, ?string $ip = null): VerificationDesactivation
    {
        $etatPistes = $this->etatDe($this->portefeuillePistes->pistesActivesDe($cible->getKey()));
        $etatComptes = $this->etatDe($this->comptesDetenus->comptesDetenusPar($cible->getKey()));
        $etat = $this->etatGlobal($etatPistes, $etatComptes);

        $verifications = [
            'pistes_actives' => $etatPistes,
            'comptes_detenus' => $etatComptes,
        ];

        $avertissements = $this->avertissements($etat, $etatPistes, $etatComptes);

        if ($etat === EtatVerification::Bloquant) {
            $this->journal->enregistrer(
                utilisateurId: $auteur->getKey(),
                action: 'desactivation_utilisateur',
                objetType: Utilisateur::class,
                objetId: $cible->getKey(),
                avant: ['actif' => $cible->actif],
                apres: ['actif' => $cible->actif, 'verifications' => $verifications, 'bloque' => true],
                ip: $ip,
            );

            return new VerificationDesactivation($etat, $verifications, $avertissements);
        }

        $avant = ['actif' => $cible->actif];

        // RG-23 (aboutit) + ADR-L1-08 couche 1 : purge immediate des jetons.
        $cible->forceFill(['actif' => false, 'updated_by' => $auteur->getKey()])->save();
        $cible->tokens()->delete();

        $this->journal->enregistrer(
            utilisateurId: $auteur->getKey(),
            action: 'desactivation_utilisateur',
            objetType: Utilisateur::class,
            objetId: $cible->getKey(),
            avant: $avant,
            apres: ['actif' => false, 'verifications' => $verifications],
            ip: $ip,
        );

        return new VerificationDesactivation($etat, $verifications, $avertissements);
    }

    /**
     * Miroir symetrique de desactiver() — decision utilisateur du
     * 2026-12-05 (POST /utilisateurs/{id}/reactiver, auparavant absent).
     * AUCUNE verification RG-23 ici : contrairement a la desactivation,
     * reactiver un compte n'orpheline jamais de piste ni de compte (seule
     * la CREATION d'un nouvel engagement pourrait poser probleme, pas la
     * simple reouverture de l'acces) — et aucune purge de jetons non plus,
     * un compte reactive n'a par construction aucun jeton a revoquer
     * (desactiver() les supprime deja tous a l'etape precedente).
     */
    public function reactiver(Utilisateur $cible, Utilisateur $auteur, ?string $ip = null): Utilisateur
    {
        $avant = ['actif' => $cible->actif];

        $cible->forceFill(['actif' => true, 'updated_by' => $auteur->getKey()])->save();

        $this->journal->enregistrer(
            utilisateurId: $auteur->getKey(),
            action: 'reactivation_utilisateur',
            objetType: Utilisateur::class,
            objetId: $cible->getKey(),
            avant: $avant,
            apres: ['actif' => true],
            ip: $ip,
        );

        return $cible;
    }

    /**
     * Le type porte la distinction (ADR-L1-07) : null = « je ne peux pas
     * repondre », 0 = « j'ai compte, il n'y en a pas ».
     */
    private function etatDe(?int $valeur): string
    {
        if ($valeur === null) {
            return 'indisponible';
        }

        return $valeur > 0 ? 'bloquant' : 'conforme';
    }

    private function etatGlobal(string $etatPistes, string $etatComptes): EtatVerification
    {
        if ($etatPistes === 'bloquant' || $etatComptes === 'bloquant') {
            return EtatVerification::Bloquant;
        }

        if ($etatPistes === 'indisponible' || $etatComptes === 'indisponible') {
            return EtatVerification::Indetermine;
        }

        return EtatVerification::Conforme;
    }

    /**
     * @return list<array{code: string, message: string}>
     */
    private function avertissements(EtatVerification $etat, string $etatPistes, string $etatComptes): array
    {
        if ($etat !== EtatVerification::Indetermine) {
            return [];
        }

        $avertissements = [];

        if ($etatPistes === 'indisponible') {
            $avertissements[] = [
                'code' => 'RG-23',
                'message' => "Verification des pistes actives non effectuee : le module qui les detient n'est pas installe (lot L2).",
            ];
        }

        if ($etatComptes === 'indisponible') {
            $avertissements[] = [
                'code' => 'RG-23',
                'message' => "Verification des comptes detenus non effectuee : le module qui les detient n'est pas installe (lot L3).",
            ];
        }

        return $avertissements;
    }
}
