<?php

namespace Modules\Suivi\Services;

use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Modules\Core\Models\Devis;
use RuntimeException;

/**
 * ARCHI-L4 § ADR-L4-06 point (4) — MEME PATRON EXACT QUE
 * Modules\Core\Services\StockageBonAccord (livre en L2) : disque prive
 * 'local' (config/filesystems.php, root = storage_path('app/private')),
 * JAMAIS servi statiquement par le serveur web.
 *
 * DEUX GARANTIES MECANIQUES :
 *
 * 1. LE NOM DE FICHIER N'EST JAMAIS ISSU D'UNE DONNEE D'ENTREE : cette
 *    classe ne recoit qu'un CONTENU BINAIRE (string) deja produit par
 *    Modules\Suivi\Services\GenerationPdfDevis et un Devis dont l'id et la
 *    filiale sont deja EN BASE — aucun nom de fichier, aucun chemin n'est
 *    pris en parametre nulle part sur ce chemin (API-L4, 422 « AUCUN NOM DE
 *    FICHIER, AUCUN CHEMIN ET AUCUN GABARIT NE SONT ACCEPTES EN ENTREE »).
 *    Le nom ecrit est un UUID genere COTE SERVEUR : une traversee de
 *    repertoire n'a donc aucune prise.
 *
 * 2. Arborescence par filiale puis par devis : devis/{filiale_id}/
 *    {devis_id}/{uuid}.pdf (ADR-L4-06). Le chemin RELATIF retourne est
 *    ecrit dans core.devis.pdf_path et NE SORT JAMAIS DE L'API (ET-09,
 *    ADR-L4-07, seuil occurrences_de_pdf_path_dans_une_sortie = 0).
 */
class StockagePdfDevis
{
    private const DISQUE = 'local';

    /**
     * Ecrit le PDF sur le disque prive et rend le chemin RELATIF a
     * persister dans core.devis.pdf_path. N'ecrit rien tant que l'appelant
     * (Modules\Suivi\Services\GenerationPdfDevis) n'a pas deja verifie que
     * le devis est numerote et porte des lignes : cette classe ne connait
     * aucune de ces regles, elle ne fait qu'ecrire quand on le lui demande.
     */
    public function stocker(string $contenuPdf, Devis $devis): string
    {
        $repertoire = sprintf('devis/%d/%d', $devis->filiale_id, $devis->getKey());
        $chemin = $repertoire.'/'.Str::uuid()->toString().'.pdf';

        $ecrit = Storage::disk(self::DISQUE)->put($chemin, $contenuPdf);

        if ($ecrit === false) {
            throw new RuntimeException('Ecriture du PDF du devis impossible.');
        }

        return $chemin;
    }

    public function nomDisque(): string
    {
        return self::DISQUE;
    }
}
