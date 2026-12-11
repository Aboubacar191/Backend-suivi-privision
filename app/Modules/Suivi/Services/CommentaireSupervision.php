<?php

namespace Modules\Suivi\Services;

use Illuminate\Support\Facades\DB;
use Modules\Core\Contracts\EmetteurNotification;
use Modules\Core\Models\Piste;
use Modules\Core\Models\Utilisateur;
use Modules\Core\Services\DemandeNotification;
use Modules\Core\Services\ResolutionDestinataires;
use Modules\Suivi\Models\CommentaireSupervision as CommentaireSupervisionModele;

/**
 * Mission BACKEND-suivi (13/10/2026), Partie 2 — suivi_commentaire_supervision
 * (EF-13.1 non numerotee, docs/schema-donnees.md ligne 538). SEUL ECRIVAIN de
 * cette table (meme patron que Modules\Suivi\Services\CircuitValidationDevis
 * pour suivi_validation_devis) : le controleur ne cree jamais la ligne
 * directement (CLAUDE.md § 2).
 *
 * MEME NOM DE CLASSE QUE Modules\Suivi\Models\CommentaireSupervision, dans un
 * NAMESPACE DIFFERENT : PRECEDENT DEJA ETABLI sur ce module par
 * Modules\Suivi\Services\LigneDevis / Modules\Suivi\Models\LigneDevis, pas
 * une premiere.
 *
 * DISCIPLINE ADR-L7-08 (meme que Modules\Suivi\Services\CircuitValidationDevis
 * et Modules\Pilotage\Jobs\CalculerSuiviPeriode) : la ligne est creee DANS une
 * transaction, l'emission de notification est appelee SEULEMENT APRES le
 * retour de DB::transaction() — Core\Services\EmissionNotification differe
 * lui-meme l'insertion a APRES COMMIT (DB::afterCommit) et intercepte toute
 * Throwable, mais n'a RIEN A FAIRE a l'interieur d'une transaction qui
 * pourrait encore etre annulee.
 *
 * DESTINATAIRE : TOUJOURS, IMPLICITEMENT, le porteur de la piste
 * (Modules\Core\Services\ResolutionDestinataires::porteurDePiste()) — DECISION
 * ECRITE ICI, VOIR LE RAPPORT DE LIVRAISON : la maquette 56 montre un
 * selecteur « Personnes notifiees » (chips + bouton « + Ajouter ») que le
 * schema documente (piste_id, auteur_id, texte, date) NE PORTE AUCUNE colonne
 * de destinataires configurables pour representer — CLAUDE.md § « a ne
 * jamais faire » interdit d'inventer une colonne absente de
 * docs/schema-donnees.md. Le sélecteur de la maquette est donc SCIEMMENT
 * OMIS cote serveur (et cote frontend, mission correspondante).
 */
class CommentaireSupervision
{
    public function __construct(
        private readonly EmetteurNotification $emetteurNotification,
        private readonly ResolutionDestinataires $resolutionDestinataires,
    ) {}

    /**
     * Cree le commentaire (filiale_id DENORMALISE depuis $piste, jamais
     * depuis l'auteur — un dirigeant_groupe a filiale_id NULL, ADR-L1-04)
     * PUIS, APRES COMMIT, notifie le porteur de la piste. AUCUNE SUPPRESSION
     * NI MODIFICATION ULTERIEURE (RG-22) : cette methode est le SEUL point
     * d'ecriture de suivi_commentaire_supervision.
     */
    public function publier(Piste $piste, Utilisateur $auteur, string $texte): CommentaireSupervisionModele
    {
        $commentaire = DB::transaction(fn (): CommentaireSupervisionModele => CommentaireSupervisionModele::query()->create([
            'filiale_id' => $piste->filiale_id,
            'piste_id' => $piste->getKey(),
            'auteur_id' => $auteur->getKey(),
            'texte' => $texte,
        ]));

        $this->emetteurNotification->emettre(new DemandeNotification(
            type: 'commentaire_supervision',
            filialeId: $piste->filiale_id,
            destinataires: $this->resolutionDestinataires->porteurDePiste($piste),
            titre: 'Commentaire de supervision',
            message: "Un dirigeant de groupe a commente la piste #{$piste->getKey()} : {$texte}",
            objetType: 'piste',
            objetId: $piste->getKey(),
        ));

        return $commentaire;
    }
}
