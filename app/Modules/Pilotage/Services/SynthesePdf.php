<?php

namespace Modules\Pilotage\Services;

use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Modules\Core\Exceptions\EchecGenerationDocument;
use Modules\Core\Models\Filiale;
use Modules\Core\Services\JournalisationExport;
use Modules\Pilotage\Models\JeuHypotheses;
use Throwable;

/**
 * API-L7 GET /pilotage/tableaux-de-bord/direction/pdf, AJOUTE le 2026-10-05
 * (ecran « Synthese PDF », decision utilisateur) — meme demarche que
 * Modules\Suivi\Services\GenerationPdfDevis (barryvdh/laravel-dompdf, deja
 * installe pour le PDF de devis, PAS openspout/x-exports) mais AUCUNE
 * PERSISTANCE : ce document n'est jamais numerote ni figé (contrairement a
 * un devis, RG-32/ADR-L4-06), il reflete l'etat courant du pilotage et se
 * regenere a chaque demande, en un seul flux synchrone — meme mode de
 * livraison que Modules\Pilotage\Services\ExportPilotage, sans table de
 * resultat intermediaire.
 *
 * AUCUNE DONNEE NOUVELLE, AUCUN RECALCUL : la totalite du contenu vient de
 * Modules\Pilotage\Services\TableauDeBord::direction(), EXACTEMENT le meme
 * tableau que GET /pilotage/tableaux-de-bord/direction (JSON) — ce service
 * n'est qu'une seconde mise en forme du meme resultat, jamais une source
 * concurrente (meme principe que GenerationPdfDevis::donneesVue() qui ne
 * relit que des colonnes deja chargees).
 */
final class SynthesePdf
{
    public function __construct(
        private readonly TableauDeBord $tableauDeBord,
        private readonly JournalisationExport $export,
    ) {}

    /**
     * @param  array{jeu_id: int|null, categorie_solution_id: int|null}  $filtres
     */
    public function direction(Filiale $filiale, JeuHypotheses $jeu, array $filtres, ?int $utilisateurId, ?string $ip): Response
    {
        $donnees = $this->tableauDeBord->direction($filiale, $jeu, $filtres);

        // Journalisation AVANT le premier octet rendu (ET-06, ET-08 — meme
        // ordre non negociable que x-exports.journalisation_avant_de_streamer) :
        // un rendu interrompu doit quand meme laisser une trace. nombre_lignes
        // vaut 1 : ce n'est pas un jeu de lignes mais UN document.
        $this->export->journaliser($utilisateurId, 'synthese-direction', $filiale->getKey(), $filtres, 1, $ip, 'pdf');

        try {
            $contenu = Pdf::loadView('pilotage::pdf.synthese-direction', $donnees)->output();
        } catch (Throwable $e) {
            Log::error("SynthesePdf::direction : echec du moteur de rendu pour la filiale #{$filiale->getKey()}.", [
                'filiale_id' => $filiale->getKey(),
                'jeu_id' => $jeu->getKey(),
                'exception' => $e->getMessage(),
            ]);

            throw new EchecGenerationDocument;
        }

        $nomFichier = $this->export->nomFichier('synthese-direction', $filiale->code, Carbon::now(), 'pdf');

        return response($contenu, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.$nomFichier.'"',
        ]);
    }
}
