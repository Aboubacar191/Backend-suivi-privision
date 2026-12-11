<?php

namespace Modules\Suivi\Services;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Modules\Core\Models\Piste;
use Modules\Core\Models\Tiers;
use Modules\Core\Models\Utilisateur;
use Modules\Suivi\Models\DocumentPiste as ModeleDocumentPiste;
use Throwable;

/**
 * Decision LLM Council D1 (16/11/2026) — gestion des documents attaches aux
 * pistes et consultables egalement depuis le tiers parent (continuite
 * documentaire Piste -> Tiers). Archivage sans suppression physique (RG-22).
 */
class DocumentPiste
{
    public function __construct(private readonly StockageDocumentPiste $stockage) {}

    /**
     * @return Collection<int, ModeleDocumentPiste>
     */
    public function listerPourPiste(Piste $piste): Collection
    {
        return ModeleDocumentPiste::query()
            ->where('piste_id', $piste->getKey())
            ->where('archive', false)
            ->with('createur')
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->get();
    }

    /**
     * Continuité documentaire Piste -> Tiers (angle mort identifie par le
     * LLM Council) : retourne tous les documents non archives des pistes non
     * archivees du tiers, en une seule requete sans N+1.
     *
     * @return Collection<int, ModeleDocumentPiste>
     */
    public function listerPourTiers(Tiers $tiers): Collection
    {
        return ModeleDocumentPiste::query()
            ->where('suivi_document_piste.filiale_id', $tiers->filiale_id)
            ->where('suivi_document_piste.archive', false)
            ->whereHas('piste', fn ($requete) => $requete->where('tiers_id', $tiers->getKey())->where('archive', false))
            ->with(['createur', 'piste'])
            ->orderByDesc('suivi_document_piste.created_at')
            ->orderByDesc('suivi_document_piste.id')
            ->get();
    }

    public function televerser(Piste $piste, UploadedFile $fichier, Utilisateur $auteur): ModeleDocumentPiste
    {
        $chemin = $this->stockage->stocker($fichier, $piste);
        $nomOriginal = mb_substr(basename($fichier->getClientOriginalName()), 0, 255);
        $mimeType = (string) $fichier->getMimeType();
        $tailleOctets = max(1, (int) $fichier->getSize());

        try {
            return DB::transaction(fn (): ModeleDocumentPiste => ModeleDocumentPiste::query()->create([
                'filiale_id' => $piste->filiale_id,
                'piste_id' => $piste->getKey(),
                'nom_original' => $nomOriginal !== '' ? $nomOriginal : 'document.pdf',
                'chemin' => $chemin,
                'mime_type' => $mimeType,
                'taille_octets' => $tailleOctets,
                'archive' => false,
                'created_by' => $auteur->getKey(),
                'updated_by' => $auteur->getKey(),
            ])->refresh());
        } catch (Throwable $exception) {
            $this->stockage->supprimer($chemin);

            throw $exception;
        }
    }

    public function archiver(ModeleDocumentPiste $document, Utilisateur $auteur): ModeleDocumentPiste
    {
        $document->archive = true;
        $document->updated_by = $auteur->getKey();
        $document->save();

        return $document->refresh();
    }
}
