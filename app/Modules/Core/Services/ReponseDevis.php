<?php

namespace Modules\Core\Services;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Modules\Core\Events\DevisAccepte;
use Modules\Core\Exceptions\DonneeInvalideMetier;
use Modules\Core\Models\Devis;
use Modules\Core\Models\Utilisateur;
use Throwable;

/**
 * ARCHI-L2 § ADR-L2-05, ADR-L2-01 point (3.d) — POST /devis/{id}/reponse.
 * accepteLe transporte core_devis.date_acceptation, la date SAISIE, jamais
 * la date de traitement (RG-P15).
 *
 * Amendement MOA du 17/09/2026 (EF-11.15, ET-09) — le « bon pour accord »
 * n'est accepte QUE quand reponse vaut accepte (verifie ici une seconde
 * fois : $document est ignore sur un refus, jamais transporte comme
 * condition de l'acceptation, RG-16 restant inchangee) et reste FACULTATIF
 * dans tous les cas.
 */
class ReponseDevis
{
    public function __construct(
        private readonly TransitionStatutDevis $transitions,
        private readonly PublicationEvenement $publication,
        private readonly StockageBonAccord $stockage,
    ) {}

    public function repondre(
        Devis $devis,
        string $reponse,
        Utilisateur $auteur,
        ?string $dateAcceptation = null,
        ?UploadedFile $document = null,
    ): Devis {
        $nouveauStatut = $this->resoudreNouveauStatut($reponse);

        $this->transitions->verifier($devis->statut, $nouveauStatut);

        $devis = $this->executerTransition($devis, $nouveauStatut, $dateAcceptation, $auteur, $document);

        if ($nouveauStatut === 'accepte') {
            $this->publication->publier(new DevisAccepte(
                devisId: $devis->getKey(),
                filialeId: $devis->filiale_id,
                pisteId: $devis->piste_id,
                montantHt: $devis->total_ht,
                devise: $devis->devise,
                accepteLe: $devis->date_acceptation->toDateString(),
                declencheurUtilisateurId: $auteur->getKey(),
            ));
        }

        return $devis;
    }

    private function resoudreNouveauStatut(string $reponse): string
    {
        return match ($reponse) {
            'accepte' => 'accepte',
            'refuse' => 'refuse',
            default => throw new DonneeInvalideMetier(
                'reponse_devis_invalide',
                "Reponse de devis invalide : {$reponse}.",
                ['reponse' => ['Valeurs autorisees : accepte, refuse.']],
            ),
        };
    }

    /**
     * Le document n'est ecrit qu'apres la verification de transition (deja
     * faite par l'appelant), ET seulement si l'issue est une acceptation :
     * un document transmis sur un refus est deja arrete en amont par
     * ReponseDevisRequest (regle prohibited_unless), mais cette deuxieme
     * garde ne coute rien et evite qu'un appelant direct du service (hors
     * HTTP) ne le persiste par erreur.
     *
     * ET-09 : un echec ne doit rien laisser derriere lui. L'ecriture disque
     * n'est pas couverte par le ROLLBACK de la transaction base de donnees ;
     * on la neutralise nous-memes dans le catch.
     */
    private function executerTransition(
        Devis $devis,
        string $nouveauStatut,
        ?string $dateAcceptation,
        Utilisateur $auteur,
        ?UploadedFile $document,
    ): Devis {
        $cheminEcrit = null;

        try {
            return DB::transaction(function () use ($devis, $nouveauStatut, $dateAcceptation, $auteur, $document, &$cheminEcrit): Devis {
                $devis->statut = $nouveauStatut;

                if ($nouveauStatut === 'accepte') {
                    $devis->date_acceptation = $dateAcceptation !== null ? Carbon::parse($dateAcceptation) : now();

                    if ($document !== null) {
                        $cheminEcrit = $this->stockage->stocker($document, $devis);
                        $devis->bon_accord_path = $cheminEcrit;
                    }
                }

                $devis->updated_by = $auteur->getKey();
                $devis->save();

                return $devis;
            });
        } catch (Throwable $exception) {
            if ($cheminEcrit !== null) {
                $this->stockage->supprimer($cheminEcrit);
            }

            throw $exception;
        }
    }
}
