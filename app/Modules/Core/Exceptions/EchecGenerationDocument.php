<?php

namespace Modules\Core\Exceptions;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

/**
 * API-L4 POST /suivi/devis/{id}/pdf, reponse 500 — ET-09, ADR-L4-07,
 * Modules\Suivi\Services\GenerationPdfDevis. Echec du moteur de rendu
 * (dompdf) : LE PDF N'EST PAS ECRIT, core.devis.pdf_path RESTE NULL.
 *
 * LE MESSAGE PUBLIC EST UNE CHAINE FIXE, JAMAIS celui de l'exception
 * sous-jacente : dompdf peut, selon la cause, faire apparaitre un chemin de
 * fichier temporaire, un chemin de police ou une trace d'execution dans son
 * propre message. L'EXPOSER REOUVRIRAIT EXACTEMENT LA FUITE FERMEE PAR
 * ADR-L4-07/ET-09 (seuil occurrences_de_pdf_path_dans_une_sortie = 0) — une
 * fuite par le canal d'erreur serait la meme fuite. C'est pourquoi ce
 * constructeur N'ACCEPTE AUCUN PARAMETRE : rien de l'exception d'origine ne
 * peut transiter jusqu'au client, meme par erreur d'appelant.
 *
 * L'exception d'origine reste, elle, journalisee cote serveur par
 * l'appelant (Modules\Suivi\Services\GenerationPdfDevis) via Log::error :
 * c'est un incident d'exploitation, pas une erreur metier — le client
 * rejoue, un echec persistant est un ticket d'exploitation.
 */
class EchecGenerationDocument extends RuntimeException
{
    private const MESSAGE_PUBLIC = "La generation du document a echoue. Reessayez ; si l'echec persiste, contactez le support.";

    public function __construct()
    {
        parent::__construct(self::MESSAGE_PUBLIC);
    }

    public function render(Request $request): JsonResponse
    {
        return response()->json([
            'message' => self::MESSAGE_PUBLIC,
            'code' => 'echec_generation_document',
        ], 500);
    }
}
