<?php

namespace Modules\Core\Contracts;

/**
 * ARCHI-L3 § ADR-L3-02 — RG-09, RG-P06, EF-P1.5. CREEE PAR L3, PREMIER
 * contrat que suivi APPORTE a core (le patron sera recopie par
 * FournisseurActivites et FournisseurOffres en L5).
 *
 * docs/architecture.md ligne 65 declare `?float` : CONTREDIT la regle 6 de
 * CLAUDE.md (jamais de flottant sur une probabilite/un ratio) et la
 * representation retenue partout ailleurs (Modules\Core\Events\
 * SpectreMisAJour transporte deja une CHAINE decimale a 4 decimales).
 * ADR-L3-02 tranche en faveur de `?string` ; la correction documentaire de
 * docs/architecture.md ligne 65 est signalee au rapport de livraison
 * (AMB-L3-06) et n'est PAS appliquee ici : docs/ est hors perimetre de cette
 * mission.
 */
interface FournisseurCouvertureDecisionnelle
{
    /**
     * RG-09 — ratio dans [0,1], CHAINE DECIMALE a quatre decimales
     * ('0.7100'), jamais un float PHP. NULL = la capacite n'existe pas
     * (module suivi absent ou inactif pour la filiale de la piste), OU la
     * couverture est INDEFINIE (spectre vide, somme des poids nulle). Dans
     * les deux cas le critere RG-P06 est SAISI MANUELLEMENT, jamais devine
     * — les trois causes distinctes rendent volontairement le meme null.
     */
    public function pourPiste(int $pisteId): ?string;
}
