<?php

namespace Modules\Suivi\Services;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Modules\Core\Models\Piste;
use RuntimeException;

/**
 * Decision LLM Council D1 (16/11/2026) — stockage prive des documents de piste
 * hors webroot sur le disque 'local' (ET-09, meme patron que
 * Modules\Core\Services\StockageBonAccord).
 */
class StockageDocumentPiste
{
    private const DISQUE = 'local';

    /**
     * @var array<string, string>
     */
    private const EXTENSIONS_ADMISES = [
        'application/pdf' => 'pdf',
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/gif' => 'gif',
        'image/webp' => 'webp',
    ];

    public function stocker(UploadedFile $fichier, Piste $piste): string
    {
        $mimeType = (string) $fichier->getMimeType();
        $extension = self::EXTENSIONS_ADMISES[$mimeType] ?? null;

        if ($extension === null) {
            throw new RuntimeException('Type de fichier non admis pour un document de piste.');
        }

        $repertoire = sprintf('documents-piste/%d/%d', $piste->filiale_id, $piste->getKey());
        $nom = Str::uuid()->toString().'.'.$extension;

        $chemin = $fichier->storeAs($repertoire, $nom, self::DISQUE);

        if ($chemin === false) {
            throw new RuntimeException('Ecriture du document de piste impossible.');
        }

        return $chemin;
    }

    public function supprimer(string $chemin): void
    {
        Storage::disk(self::DISQUE)->delete($chemin);
    }

    public function existe(string $chemin): bool
    {
        return Storage::disk(self::DISQUE)->exists($chemin);
    }

    public function nomDisque(): string
    {
        return self::DISQUE;
    }
}
